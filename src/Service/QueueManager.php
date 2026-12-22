<?php

declare(strict_types=1);

namespace App\Service;

use App\Entity\JobQueue;
use Doctrine\ORM\EntityManagerInterface;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

class QueueManager
{
    private $processAliveChecker = null;

    public function __construct(
        private readonly EntityManagerInterface $entityManager,
        #[Target('job_lifecycle.state_machine')]
        private readonly WorkflowInterface $jobLifecycleStateMachine,
    ) {}

    public function setProcessAliveChecker(?callable $checker): void
    {
        $this->processAliveChecker = $checker;
    }

    public function dispatch(string $source, array $payload): JobQueue
    {
        return $this->dispatchWithReceipt($source, $payload)['job'];
    }

    /** @return array{job:JobQueue,deduplicated:bool} */
    public function dispatchWithReceipt(string $source, array $payload): array
    {
        if ($source === 'assistant') { throw new \DomainException('actor_removed'); }
        if (ProfileExpertiseAdmission::blocksKind($payload['job'] ?? $payload['type'] ?? $payload['phase'] ?? null)) {
            ProfileExpertiseAdmission::assertOpen();
        }
        $identity = $this->admissionIdentity($source, $payload);
        $conn = $this->entityManager->getConnection();
        // A caller-owned read transaction could prevent the SQLite write lock
        // from being acquired safely. Admission owns its transaction boundary.
        if ($conn->isTransactionActive()) {
            throw new \LogicException('queue_admission_requires_own_transaction');
        }
        $conn->beginTransaction();
        try {
            $params = [
                'insert_source' => $source,
                'insert_payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION),
                'insert_created' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'),
            ];
            $sql = "INSERT INTO job_queue (source,status,payload,created_at,progress,has_error,attempts)\n"
                . "SELECT :insert_source,'waiting',:insert_payload,:insert_created,0,0,0";
            if ($identity !== null) {
                [$predicate, $identityParams] = $identity;
                $sql .= " WHERE NOT EXISTS (SELECT 1 FROM job_queue WHERE " . $predicate . ")";
                $params += $identityParams;
            }
            // First DB operation inside the transaction is a write statement.
            // SQLite serializes writers before evaluating NOT EXISTS. No
            // pre-admission SELECT, filesystem mutex or second queue is used.
            $affected = $conn->executeStatement($sql, $params);
            if ($affected === 1) {
                $id = (int) $conn->lastInsertId();
                $deduplicated = false;
            } elseif ($affected === 0 && $identity !== null) {
                $id = (int) $conn->fetchOne("SELECT id FROM job_queue WHERE " . $predicate . " ORDER BY id ASC LIMIT 1", $identityParams);
                $deduplicated = true;
            } else {
                throw new \RuntimeException('queue_admission_unexpected_rowcount');
            }
            if ($id < 1) { throw new \RuntimeException('queue_admission_receipt_missing'); }
            $this->entityManager->clear();
            $job = $this->entityManager->find(JobQueue::class, $id);
            if (!$job instanceof JobQueue) { throw new \RuntimeException('queue_admission_entity_missing'); }
            $conn->commit();
            return ['job' => $job, 'deduplicated' => $deduplicated];
        } catch (\Throwable $error) {
            if ($conn->isTransactionActive()) { $conn->rollBack(); }
            $this->entityManager->clear();
            throw $error;
        }
    }

    /** Preserve the established active-job identity and alias precedence. */
    private function admissionIdentity(string $source, array $payload): ?array
    {
        $jobType = trim((string) ($payload['job'] ?? $payload['phase'] ?? $payload['type'] ?? ''));
        $songId = $payload['song_id'] ?? null;
        if ($jobType === '' || $songId === null || $songId === '' || !is_scalar($songId)) { return null; }
        $predicate = "source = :source AND status IN ('waiting', 'progressing', 'cancelling') AND COALESCE(json_extract(payload, '$.job'), json_extract(payload, '$.phase'), json_extract(payload, '$.type')) = :job_type AND CAST(json_extract(payload, '$.song_id') AS TEXT) = :song_id";
        $parameters = ['source' => $source, 'job_type' => $jobType, 'song_id' => (string) $songId];
        if ($jobType === 'profile_chatgpt') {
            $predicate .= " AND CAST(json_extract(payload, '$.run_id') AS INTEGER) = :run AND CAST(json_extract(payload, '$.prompt_revision_id') AS INTEGER) = :revision";
            $parameters += ['run' => (int) ($payload['run_id'] ?? 0), 'revision' => (int) ($payload['prompt_revision_id'] ?? 0)];
        }
        return [$predicate, $parameters];
    }

    public function findActiveDuplicate(string $source, array $payload): ?JobQueue
    {
        $identity = $this->admissionIdentity($source, $payload);
        if ($identity === null) { return null; }
        [$predicate, $parameters] = $identity;
        $id = $this->entityManager->getConnection()->fetchOne(
            "SELECT id FROM job_queue WHERE " . $predicate . " ORDER BY id ASC LIMIT 1", $parameters
        );
        if ($id === false || $id === null) { return null; }
        $this->entityManager->clear();
        $found = $this->entityManager->find(JobQueue::class, (int) $id);
        return $found instanceof JobQueue ? $found : null;
    }
    public function attachWorkerPid(int $id, int $pid): ?JobQueue
    {
        if ($pid <= 0) { return null; }
        $this->entityManager->clear();
        $job = $this->entityManager->find(JobQueue::class, $id);
        if (!$job instanceof JobQueue || $job->isTerminal()) { return $job instanceof JobQueue ? $job : null; }
        $job->setWorkerPid($pid);
        $this->entityManager->flush();
        return $job;
    }

    public function claimNextWaiting(): ?JobQueue
    {
        // Hold all claims, including REST claims, while a recovery receipt is pending.
        if (is_file(\App\Service\QueueBarrierPaths::stoppedCancellation(dirname(__DIR__, 2)))) return null;
        // Pause VOLONTAIRE : bloque toute nouvelle réclamation (bouton « Suspendre » ou arrêt ezs).
        if (\App\Service\QueueBarrierPaths::readVoluntaryPause() !== null) return null;
        // EZS_QUEUE_STOP_ON_KO_R1: persistent pause is authoritative for GO.
        // This is checked before each claim, including after an EZS restart.
        // The global consumer lock prevents a concurrent pause/claim on MAIN.
        $pausePath = \App\Service\QueueBarrierPaths::pause(dirname(__DIR__, 2));
        // EZS_FIFO_ACTIVE_RETRY_R1B: while blocked, ONLY the exact failed job
        // may be re-executed after its explicit manual retry has set waiting.
        $blockedId = null;
        if (is_file($pausePath)) {
            $rawPause = @file_get_contents($pausePath);
            $pause = is_string($rawPause) ? json_decode($rawPause, true) : null;
            if (!is_array($pause) || ($pause['schema'] ?? null) !== 'ezs.queue.pause_on_ko.v1'
                || !is_int($pause['global_job_id'] ?? null) || $pause['global_job_id'] <= 0) {
                return null; // unreadable barrier: fail closed
            }
            $blockedId = $pause['global_job_id'];
        }
        $conn = $this->entityManager->getConnection();
        $conn->beginTransaction();
        try {
            // Garde attempts>0 (jobs KO en attente de relance manuelle) — sauf marqueur de
            // reprise (pause volontaire OU relance manuelle/auto autorisée : le marqueur
            // PROUVE que la reprise a été autorisée, la barrière peut avoir été nettoyée
            // entre-temps par isPausedOnError(), sinon le job resterait bloqué à jamais).
            if ($blockedId === null && (int) $conn->fetchOne("SELECT COUNT(*) FROM job_queue WHERE status='waiting' AND attempts>0 AND (error_message IS NULL OR error_message NOT IN ('voluntary_pause_resume','manual_retry_authorized_v1','auto_profile_retry_authorized_v1'))") > 0) { $conn->commit(); return null; }
            $activeCount = (int) $conn->fetchOne("SELECT COUNT(*) FROM job_queue WHERE status IN ('progressing', 'cancelling')");
            if ($activeCount > 0 || $this->pendingWaitingCancellations() !== []) { $conn->commit(); return null; }
            $id = $blockedId !== null
                ? $conn->fetchOne("SELECT id FROM job_queue WHERE id = :id AND status = 'waiting' AND error_message IN ('manual_retry_authorized_v1', 'auto_profile_retry_authorized_v1') LIMIT 1", ['id' => $blockedId])
                : $conn->fetchOne("SELECT id FROM job_queue WHERE status = 'waiting' AND (attempts = 0 OR error_message IN ('voluntary_pause_resume','manual_retry_authorized_v1','auto_profile_retry_authorized_v1')) ORDER BY created_at ASC, id ASC LIMIT 1");
            if ($id === false || $id === null) { $conn->commit(); return null; }
            $this->entityManager->clear();
            $job = $this->entityManager->find(JobQueue::class, (int) $id);
            if (!$job instanceof JobQueue || !$this->jobLifecycleStateMachine->can($job, 'start')) { $conn->commit(); return null; }
            $this->jobLifecycleStateMachine->apply($job, 'start');
            $job->setProgress(0)->setWorkerPid(null)->incrementAttempts();
            $updated = $conn->executeStatement(
                "UPDATE job_queue SET status = :status, progress = 0, worker_pid = NULL, error_message = NULL, attempts = :attempts, updated_at = :now WHERE id = :id AND status = 'waiting'",
                ['status' => $job->getStatus(), 'attempts' => $job->getAttempts(), 'now' => (new \DateTimeImmutable())->format('Y-m-d H:i:s'), 'id' => (int) $id]
            );
            $conn->commit();
            return $updated === 1 ? $job : null;
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) { $conn->rollBack(); }
            throw $e;
        }
    }
    public function claimNextPending(): ?JobQueue { return $this->claimNextWaiting(); }

    public function updateProgress(int $id, int $progress): ?JobQueue
    {
        $this->entityManager->clear();
        $job = $this->entityManager->find(JobQueue::class, $id);
        if (!$job instanceof JobQueue) { return null; }
        if ($job->getStatus() !== JobQueue::STATUS_PROGRESSING) { return $job; }
        $job->setProgress($progress);
        $this->entityManager->flush();
        return $job;
    }

    public function requestCancel(int $id): ?JobQueue
    {
        $this->entityManager->clear();
        $job = $this->entityManager->find(JobQueue::class, $id);
        if (!$job instanceof JobQueue) { return null; }
        if ($job->isTerminal() || $job->getStatus() === JobQueue::STATUS_CANCELLING) { return $job; }
        if ($this->jobLifecycleStateMachine->can($job, 'cancel')) {
            $this->jobLifecycleStateMachine->apply($job, 'cancel');
            $job->setHasError(false)->setWorkerPid(null)->setErrorMessage('Annulé');
            $this->entityManager->flush();
            return $job;
        }
        if ($this->jobLifecycleStateMachine->can($job, 'request_cancel')) {
            $this->jobLifecycleStateMachine->apply($job, 'request_cancel');
            $job->setHasError(false)->setErrorMessage('Annulation demandée');
            $this->entityManager->flush();
            return $job;
        }
        return $job;
    }
    public function confirmCancel(int $id): ?JobQueue
    {
        $this->entityManager->clear();
        $job = $this->entityManager->find(JobQueue::class, $id);
        if (!$job instanceof JobQueue) { return null; }
        $pid = $job->getWorkerPid();
        if ($pid !== null && $pid > 0 && $this->isProcessAlive($pid)) { return $job; }
        if ($this->jobLifecycleStateMachine->can($job, 'confirm_cancel')) {
            $this->jobLifecycleStateMachine->apply($job, 'confirm_cancel');
            $job->setHasError(false)->setWorkerPid(null)->setErrorMessage('Annulé');
            $this->entityManager->flush();
        }
        return $job;
    }
    public function markEnded(int $id, bool $hasError = false, ?string $errorMessage = null): ?JobQueue
    {
        $this->entityManager->clear();
        $job = $this->entityManager->find(JobQueue::class, $id);
        if (!$job instanceof JobQueue) { return null; }
        if ($job->isTerminal()) { return $job; }
        if ($job->getStatus() === JobQueue::STATUS_CANCELLING && $this->jobLifecycleStateMachine->can($job, 'confirm_cancel')) {
            $this->jobLifecycleStateMachine->apply($job, 'confirm_cancel');
            $job->setHasError(false)->setWorkerPid(null)->setErrorMessage('Annulé');
            $this->entityManager->flush();
            return $job;
        }
        if ($hasError && $job->getStatus() === JobQueue::STATUS_PROGRESSING) { $this->persistKoBarrier($id, 'worker_failed'); }
        $transition = $hasError ? 'fail' : 'complete';
        if (!$this->jobLifecycleStateMachine->can($job, $transition)) { return $job; }
        $this->jobLifecycleStateMachine->apply($job, $transition);
        $job->setHasError($hasError)->setWorkerPid(null);
        if ($hasError) { $job->setErrorMessage($errorMessage); } else { $job->setProgress(100)->setErrorMessage(null); }
        $this->entityManager->flush();
        return $job;
    }

    public function markCompletedIfActive(int $id): ?JobQueue { $this->entityManager->clear(); $job = $this->entityManager->find(JobQueue::class, $id); if (!$job instanceof JobQueue) { return null; } return $job->isTerminal() ? $job : $this->markEnded($id, false, null); }
    public function markCompleted(int $id): ?JobQueue { return $this->markEnded($id, false, null); }
    public function markFailed(int $id, ?string $errorMessage = null): ?JobQueue { return $this->markEnded($id, true, $errorMessage); }
    public function retry(int $id, bool $manual = false, ?int $automaticAttempt = null): ?JobQueue
    {
        if (!$manual && $automaticAttempt === null) return null;
        if ($manual && $automaticAttempt !== null) return null;
        $pause = json_decode((string) @file_get_contents(QueueBarrierPaths::pause(dirname(__DIR__, 2))), true);
        if (!is_array($pause) || ($pause['schema'] ?? null) !== 'ezs.queue.pause_on_ko.v1' || ($pause['global_job_id'] ?? null) !== $id) return null;
        $marker = 'manual_retry_authorized_v1';
        $fence = '';
        $parameters = ['id'=>$id];
        if (!$manual) {
            $job = $this->findForStoppedCancellation($id);
            if (!$job instanceof JobQueue || $job->getAttempts() !== $automaticAttempt
                || !ProfileRetryPolicy::eligible($job, $pause, time())) return null;
            $marker = 'auto_profile_retry_authorized_v1';
            $fence = ' AND attempts = :attempt AND error_message = :expected_error AND worker_pid IS NULL';
            $parameters += ['attempt'=>$automaticAttempt, 'expected_error'=>$job->getErrorMessage()];
        }
        $conn = $this->entityManager->getConnection();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $updated = $conn->executeStatement(
            "UPDATE job_queue SET status = 'waiting', progress = 0, has_error = 0, error_message = :marker, worker_pid = NULL, updated_at = :now WHERE id = :id AND status = 'ended' AND has_error = 1" . $fence,
            $parameters + ['now'=>$now, 'marker'=>$marker]
        );
        $this->entityManager->clear();
        return $updated === 1 ? $this->entityManager->find(JobQueue::class, $id) : null;
    }

    public function pendingWaitingCancellations(): array
    {
        return array_map('intval', $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM job_queue WHERE status='cancelled' AND error_message='cancel_pending_lab_ack' ORDER BY id"));
    }

    public function reserveWaitingCancellation(int $id): bool
    {
        $job = $this->findForStoppedCancellation($id);
        if (!$job instanceof JobQueue || QueueCancellationRecovery::identity($job) === null
            || $job->getStatus() !== 'waiting' || $job->getAttempts() !== 0 || $job->getWorkerPid() !== null
            || !$this->jobLifecycleStateMachine->can($job, 'cancel')) return false;
        $this->jobLifecycleStateMachine->apply($job, 'cancel');
        if ($job->getStatus() !== 'cancelled') return false;
        $n=$this->entityManager->getConnection()->executeStatement(
            "UPDATE job_queue SET status='cancelled',has_error=0,error_message='cancel_pending_lab_ack',updated_at=:now WHERE id=:id AND status='waiting' AND attempts=0 AND worker_pid IS NULL",
            ['id'=>$id,'now'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        $this->entityManager->clear();
        return $n===1;
    }

    public function ackWaitingCancellation(int $id): bool
    {
        $n=$this->entityManager->getConnection()->executeStatement(
            "UPDATE job_queue SET error_message='Annulé',updated_at=:now WHERE id=:id AND status='cancelled' AND attempts=0 AND worker_pid IS NULL AND error_message='cancel_pending_lab_ack'",
            ['id'=>$id,'now'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s')]);
        $this->entityManager->clear();
        return $n===1;
    }

    public function delete(int $id): bool
    {
        $conn = $this->entityManager->getConnection();
        $deleted = $conn->executeStatement(
            "DELETE FROM job_queue WHERE id = :id AND status IN ('cancelled', 'ended') AND (error_message IS NULL OR error_message <> 'cancel_pending_lab_ack')",
            ['id' => $id]
        );
        $this->entityManager->clear();
        if ($deleted === 1) {
            $this->releasePauseIfBlockedBy($id);
        }
        return $deleted === 1;
    }

    /**
     * EZS_QUEUE_STOP_ON_KO_R1: the persistent pause is only released by a successful
     * retry of the blocking job. If that job is deleted from the bin (operator
     * acknowledgement of the KO cause), the barrier must not outlive it and freeze
     * the FIFO forever with no retry button left.
     */
    private function releasePauseIfBlockedBy(int $id): void
    {
        $pausePath = QueueBarrierPaths::pause(dirname(__DIR__, 2));
        if (!is_file($pausePath)) return;
        $raw = @file_get_contents($pausePath);
        $pause = is_string($raw) ? json_decode($raw, true) : null;
        if (is_array($pause) && ($pause['schema'] ?? null) === 'ezs.queue.pause_on_ko.v1'
            && ($pause['global_job_id'] ?? null) === $id) {
            @unlink($pausePath);
        }
    }

    /**
     * Pause-on-KO effective : le fichier de pause ne compte que si le job bloquant
     * est encore en erreur (ou en cours de relance). Sinon le fichier est périmé,
     * on le supprime et la FIFO n'est plus suspendue.
     */
    public function isPausedOnError(): bool
    {
        $pausePath = QueueBarrierPaths::pause(dirname(__DIR__, 2));
        if (!is_file($pausePath)) return false;
        $raw = @file_get_contents($pausePath);
        $pause = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($pause) || ($pause['schema'] ?? null) !== 'ezs.queue.pause_on_ko.v1'
            || !is_int($pause['global_job_id'] ?? null) || $pause['global_job_id'] <= 0) {
            @unlink($pausePath);
            return false;
        }
        $id = (int) $pause['global_job_id'];
        $row = $this->entityManager->getConnection()->fetchAssociative(
            'SELECT status, has_error FROM job_queue WHERE id = ?',
            [$id]
        );
        if (!is_array($row)) { @unlink($pausePath); return false; }
        // Pause effective seulement tant que le job bloquant est terminé EN ERREUR.
        // Dès qu'il est relancé (waiting/progressing) ou terminé OK, la barrière est levée.
        $stillKo = ($row['status'] === 'ended' && (int) $row['has_error'] === 1);
        if (!$stillKo) { @unlink($pausePath); return false; }
        return true;
    }

    /** Exact identity read; the consumer owns the recovery procedure. */
    public function findForStoppedCancellation(int $id): ?JobQueue
    {
        $this->entityManager->clear();
        $job = $this->entityManager->find(JobQueue::class, $id);
        return $job instanceof JobQueue ? $job : null;
    }

    public function isOnlyActiveForStoppedCancellation(int $id): bool
    {
        $rows = $this->entityManager->getConnection()->fetchFirstColumn(
            "SELECT id FROM job_queue WHERE status IN ('progressing','cancelling') ORDER BY id"
        );
        return count($rows) === 1 && (int)$rows[0] === $id;
    }

    /** Called after explicit stop evidence and verified LAB acknowledgement. */
    public function confirmStoppedCancellation(int $id, int $attempt, ?int $pid): ?JobQueue
    {
        $conn = $this->entityManager->getConnection();
        $conn->beginTransaction();
        try {
            $job = $this->findForStoppedCancellation($id);
            if (!$job instanceof JobQueue || $job->getStatus() !== JobQueue::STATUS_CANCELLING
                || $job->getAttempts() !== $attempt
                || $job->getWorkerPid() !== $pid || !$this->isOnlyActiveForStoppedCancellation($id)
                || !$this->jobLifecycleStateMachine->can($job, 'confirm_cancel')) {
                $conn->commit();
                return null;
            }
            $this->jobLifecycleStateMachine->apply($job, 'confirm_cancel');
            if ($job->getStatus() !== JobQueue::STATUS_CANCELLED) throw new \RuntimeException('recovery_workflow_target_invalid');
            $job->setHasError(false)->setWorkerPid(null)->setErrorMessage('Annulé');
            $changed = $conn->executeStatement(
                "UPDATE job_queue SET status=:target,worker_pid=NULL,has_error=0,error_message=:message,updated_at=:now
                 WHERE id=:id AND status='cancelling' AND attempts=:attempt
                 AND ((worker_pid IS NULL AND :pid IS NULL) OR worker_pid=:pid)",
                ['target'=>$job->getStatus(),'message'=>'Annulé','now'=>(new \DateTimeImmutable())->format('Y-m-d H:i:s'),
                 'id'=>$id,'attempt'=>$attempt,'pid'=>$pid]
            );
            if ($changed !== 1) {
                $conn->commit();
                $this->entityManager->clear();
                return null;
            }
            $conn->commit();
            return $this->findForStoppedCancellation($id);
        } catch (\Throwable $e) {
            if ($conn->isTransactionActive()) $conn->rollBack();
            $this->entityManager->clear();
            throw $e;
        }
    }

    /** Fail closed before releasing the active slot. Never overwrite another blocker. */
    private function persistKoBarrier(int $id, string $reason): void
    {
        $path = QueueBarrierPaths::pause(dirname(__DIR__, 2));
        if (is_file($path)) {
            $record = json_decode((string) file_get_contents($path), true);
            if (!is_array($record) || ($record['schema'] ?? null) !== 'ezs.queue.pause_on_ko.v1' || ($record['global_job_id'] ?? null) !== $id) {
                throw new \RuntimeException('queue_existing_barrier_conflict');
            }
            return;
        }
        $f = fopen($path, 'x');
        if ($f === false) throw new \RuntimeException('queue_barrier_create_failed');
        try {
            $data = json_encode(['schema'=>'ezs.queue.pause_on_ko.v1','global_job_id'=>$id,'reason'=>$reason,'at_utc'=>gmdate('c')], JSON_THROW_ON_ERROR)."\n";
            if (fwrite($f, $data) !== strlen($data) || !fflush($f) || (function_exists('fsync') && !fsync($f))) throw new \RuntimeException('queue_barrier_write_failed');
        } finally { fclose($f); }
    }

    public function recoverInterruptedJobs(int $staleTimeoutSeconds = 0): int
    {
        $conn = $this->entityManager->getConnection();
        $now = (new \DateTimeImmutable())->format('Y-m-d H:i:s');
        $sql = "SELECT id, status, worker_pid FROM job_queue WHERE status IN ('progressing', 'cancelling')";
        $params = [];
        if ($staleTimeoutSeconds > 0) {
            $sql .= " AND COALESCE(updated_at, created_at) <= :threshold";
            $params['threshold'] = (new \DateTimeImmutable(sprintf('-%d seconds', $staleTimeoutSeconds)))->format('Y-m-d H:i:s');
        }
        $recovered = 0;
        foreach ($conn->fetchAllAssociative($sql, $params) as $row) {
            $id = (int) $row['id'];
            $status = (string) $row['status'];
            $pid = isset($row['worker_pid']) && $row['worker_pid'] !== null ? (int) $row['worker_pid'] : null;
            if ($pid !== null && $pid > 0 && $this->isProcessAlive($pid)) { continue; }
            if ($status === JobQueue::STATUS_CANCELLING) {
                $recovered += (int) $conn->executeStatement("UPDATE job_queue SET status = 'cancelled', worker_pid = NULL, has_error = 0, error_message = 'Annulé', updated_at = :now WHERE id = :id AND status = 'cancelling'", ['now' => $now, 'id' => $id]);
                continue;
            }
            $this->persistKoBarrier($id, 'executor_interrupted');
            $recovered += (int) $conn->executeStatement("UPDATE job_queue SET status = 'ended', has_error = 1, error_message = 'executor_interrupted', worker_pid = NULL, updated_at = :now WHERE id = :id AND status = 'progressing'", ['now' => $now, 'id' => $id]);
            EzsFifoTrace::log('EZS_INTERRUPTED_KO', ['global_job_id'=>$id]);
        }
        $this->entityManager->clear();
        return $recovered;
    }

    public function isProcessAlive(int $pid): bool
    {
        if ($pid <= 0) { return false; }
        if ($this->processAliveChecker !== null) { return (bool) ($this->processAliveChecker)($pid); }
        if (PHP_OS_FAMILY === 'Windows') {
            $output = @shell_exec(sprintf('tasklist /FI "PID eq %d" /FO CSV /NH 2>NUL', $pid));
            return is_string($output) && trim($output) !== '' && str_contains($output, sprintf('"%d"', $pid));
        }
        if (is_dir('/proc/' . $pid)) { return true; }
        return function_exists('posix_kill') && @posix_kill($pid, 0);
    }

    /**
     * Pause volontaire de la FIFO : barrière persistante + les jobs 'progressing'
     * passent en 'paused' (suspendus, PAS annulés). Aucun nouveau claim tant que la
     * barrière est là. Source : 'manual' (bouton) ou 'ezs_stop' (arrêt ezs).
     *
     * @return array{paused: bool, reason: string, source: string, paused_jobs: list<int>, barrier: string}
     */
    public function pauseVoluntary(string $reason = 'pause volontaire', string $source = 'manual'): array
    {
        $root = dirname(__DIR__, 2);
        // Ne JAMAIS écraser une barrière d'une autre source : une pause manuelle survit
        // à un ezs stop/start (qui ne gère que sa propre barrière source=ezs_stop).
        $existing = QueueBarrierPaths::readVoluntaryPause($root);
        if ($existing === null || ($existing['source'] ?? null) === $source) {
            $barrier = [
                'schema' => 'ezs.queue.pause_voluntary.v1',
                'paused_at' => gmdate('c'),
                'reason' => $reason,
                'source' => $source,
            ];
            @file_put_contents(QueueBarrierPaths::pauseVoluntary($root), json_encode($barrier, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        }

        $pausedJobs = [];
        $conn = $this->entityManager->getConnection();
        foreach ($conn->fetchAllAssociative("SELECT id FROM job_queue WHERE status='progressing'") as $row) {
            $id = (int) $row['id'];
            $this->entityManager->clear();
            $job = $this->entityManager->find(JobQueue::class, $id);
            if ($job instanceof JobQueue && $this->jobLifecycleStateMachine->can($job, 'pause_job')) {
                $this->jobLifecycleStateMachine->apply($job, 'pause_job');
                $job->setWorkerPid(null);
                $this->entityManager->flush();
                $pausedJobs[] = $id;
            }
        }
        return ['paused' => true, 'reason' => $reason, 'source' => $source, 'paused_jobs' => $pausedJobs, 'barrier' => QueueBarrierPaths::pauseVoluntary($root)];
    }

    /**
     * Reprise après pause volontaire : supprime la barrière (si $source est null, toute
     * barrière volontaire est levée ; sinon seules les barrières de cette source, ex.
     * 'ezs_stop' levé automatiquement au start) et les jobs 'paused' repartent en
     * 'waiting' avec le marqueur 'voluntary_pause_resume' -> ils sont réclamés
     * automatiquement par la FIFO (attempts conservés, ce n'étaient pas des KO).
     *
     * @return array{resumed: bool, source_filter: ?string, resumed_jobs: list<int>, barrier_removed: bool}
     */
    public function resumeVoluntary(?string $source = null): array
    {
        $root = dirname(__DIR__, 2);
        $path = QueueBarrierPaths::pauseVoluntary($root);
        $current = QueueBarrierPaths::readVoluntaryPause($root);
        $barrierRemoved = false;
        if ($current !== null && ($source === null || ($current['source'] ?? null) === $source)) {
            @unlink($path);
            $barrierRemoved = true;
        }

        $resumedJobs = [];
        $conn = $this->entityManager->getConnection();
        foreach ($conn->fetchAllAssociative("SELECT id FROM job_queue WHERE status='paused'") as $row) {
            $id = (int) $row['id'];
            $this->entityManager->clear();
            $job = $this->entityManager->find(JobQueue::class, $id);
            if ($job instanceof JobQueue && $this->jobLifecycleStateMachine->can($job, 'resume_job')) {
                $this->jobLifecycleStateMachine->apply($job, 'resume_job');
                $job->setErrorMessage('voluntary_pause_resume');
                $this->entityManager->flush();
                $resumedJobs[] = $id;
            }
        }
        return ['resumed' => true, 'source_filter' => $source, 'resumed_jobs' => $resumedJobs, 'barrier_removed' => $barrierRemoved];
    }

    /** État de la pause volontaire (lisible aussi via QueueBarrierPaths::readVoluntaryPause par toutes les applis). */
    public function voluntaryPauseState(): ?array
    {
        return QueueBarrierPaths::readVoluntaryPause();
    }
}