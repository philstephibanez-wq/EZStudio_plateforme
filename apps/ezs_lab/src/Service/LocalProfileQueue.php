<?php

declare(strict_types=1);

namespace EZSLab\Service;

use App\Entity\JobQueue;
use App\Service\OrchestratorQueueClient;
use Symfony\Component\DependencyInjection\Attribute\Target;
use Symfony\Component\Workflow\WorkflowInterface;

/** Local admission + REST dispatch to central Orchestrator queue. */
final class LocalProfileQueue
{
    public function __construct(
        private readonly Database $db,
        private readonly WorkbenchCatalog $catalog,
        private readonly AnalysisRunRegistry $runs,
        private readonly OrchestratorQueueClient $orchestratorQueue,
        #[Target('job_lifecycle.state_machine')]
        private readonly WorkflowInterface $jobLifecycleStateMachine,
    ) {}

    /** @return array{job_id:int,run_id:int,queue_id:?int,created:bool} */
    /** Dernier job profile vivant (queued/running) pour une chanson, s'il a bien été admis globalement. */
    public function latestAdmittedJob(int $songId): ?array
    {
        $stmt = $this->db->pdo()->prepare("SELECT id AS job_id, scientific_run_id AS run_id, request_json FROM analysis_jobs
            WHERE song_id=? AND kind='profile' AND dispatch_owner='lab'
            AND status IN ('queued','running','cancelling')
            ORDER BY id DESC LIMIT 1");
        $stmt->execute([$songId]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }
        $request = json_decode((string)($row['request_json'] ?? ''), true);
        if (!is_array($request) || (int)($request['orchestrator_queue_id'] ?? 0) <= 0) {
            return null;
        }
        return ['job_id' => (int)$row['job_id'], 'run_id' => (int)$row['scientific_run_id']];
    }

    public function enqueue(int $songId): array
    {
        $song = $this->catalog->selectedSong($songId);
        if (!$song || !in_array($songId, array_map('intval', $song['song_ids'] ?? [(int)$song['id']]), true)) {
            throw new \DomainException('profile_song_missing');
        }
        $source = $this->catalog->sourcePath($song);
        if ($source === null || !is_file($source)) {
            throw new \DomainException('profile_source_missing');
        }
        $pdo = $this->db->pdo();
        if ($pdo->inTransaction()) throw new \LogicException('profile_admission_transaction_active');
        $pdo->exec('BEGIN IMMEDIATE');
        $transactionOpen = true;
        try {
            $songIds = array_map('intval', $song['song_ids'] ?? [(int)$song['id']]);
            $marks = implode(',', array_fill(0, count($songIds), '?'));
            $stmt = $pdo->prepare("SELECT id,scientific_run_id FROM analysis_jobs
                WHERE song_id IN ($marks) AND kind='profile' AND dispatch_owner='lab'
                AND status IN ('queued','running','cancelling')
                ORDER BY id DESC LIMIT 1");
            $stmt->execute($songIds);
            $existing = $stmt->fetch(\PDO::FETCH_ASSOC);
            if ($existing) {
                // The LAB row is a technical work record, NOT the authoritative FIFO.
                // A queued record without an Orchestrator ID must be admitted globally.
                $pdo->exec('COMMIT');
                $transactionOpen = false;
                $jobId = (int)$existing['id'];
                $runId = (int)$existing['scientific_run_id'];
                $job = $this->db->analysisJob($jobId);
                if (!$job || (string)($job['status'] ?? '') !== 'queued') {
                    throw new \RuntimeException('profile_existing_job_not_queueable');
                }
                $request = json_decode((string)($job['request_json'] ?? ''), true);
                if (!is_array($request) || (int)($request['scientific_run_id'] ?? 0) !== $runId) {
                    throw new \RuntimeException('profile_existing_job_context_invalid');
                }
                if ((int)($request['orchestrator_queue_id'] ?? 0) > 0) {
                    // Do not silently re-admit a potentially failed/ended global job.
                    throw new \RuntimeException('profile_existing_global_job_requires_status_check');
                }
                $dispatched = $this->orchestratorQueue->dispatch('lab', [
                    'job' => 'profile',
                    'category' => 'Analyse',
                    'label' => trim(trim((string)($song['title'] ?? '')) . ' — ' . trim((string)($song['artist'] ?? '')), ' —'),
                    'analysis_job_id' => $jobId,
                    'scientific_run_id' => $runId,
                    'song_id' => (int)$job['song_id'],
                    // R4B1: Orchestrator stores identity only. LAB resolves its own resources.
                    'audio_sha256' => (string)$song['audio_sha256'],
                ]);
                $queueId = (int)($dispatched['queue_id'] ?? 0);
                if ($queueId <= 0 || !in_array((string)($dispatched['status'] ?? ''), ['waiting','progressing'], true)) {
                    throw new \RuntimeException('profile_global_admission_not_confirmed');
                }
                $request['orchestrator_queue_id'] = $queueId;
                $update = $pdo->prepare("UPDATE analysis_jobs SET request_json=?,updated_at=? WHERE id=? AND kind='profile' AND status='queued' AND dispatch_owner='lab'");
                $update->execute([
                    json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                    gmdate('c'), $jobId,
                ]);
                // The worker may already have claimed this record after dispatch;
                // a zero-row CAS here is not permission to launch another job.
                $this->runs->setLabel($runId, 'orchestrator_queue_id', (string)$queueId);
                return [
                    'job_id' => $jobId,
                    'run_id' => $runId,
                    'queue_id' => $queueId,
                    'created' => false,
                ];
            }
            $run = $this->runs->createRun((int)$song['id'], 'profile', [
                'name' => 'ezstudio-profile-modules',
                'version' => 'r3b31',
                'model' => 'multi-engine-profile-modules',
            ], [
                'audio_sha256' => (string)$song['audio_sha256'],
                'output_contract' => 'ezstudio.profile.v1',
                'automatic_next_stage' => false,
            ]);
            $runId = (int)$run['id'];
            $hash = (string)$song['audio_sha256'];
            $request = [
                'scientific_run_id' => $runId,
                'audio_hash' => $hash,
                'output_contract' => 'ezstudio.profile.v1',
                'automatic_next_stage' => false,
            ];
            $now = gmdate('c');
            $stmt = $pdo->prepare('INSERT INTO analysis_jobs
                (run_id,scientific_run_id,song_id,kind,status,progress,request_json,error,created_at,updated_at,dispatch_owner)
                VALUES(NULL,?,?,?,?,?,?,?,?,?,?)');
            $stmt->execute([$runId,(int)$song['id'],'profile','queued',0,
                json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                null,$now,$now,'lab']);
            $jobId = (int)$pdo->lastInsertId();
            $this->runs->setAlias($runId, 'analysis_job', (string)$jobId);
            $this->runs->setLabel($runId, 'analysis_job_id', (string)$jobId);
            $this->runs->setLabel($runId, 'automatic_next_stage', 'false');
            $this->runs->setLabel($runId, 'progress', '0');
            $this->runs->setState($runId, 'queued');
            $pdo->exec('COMMIT');
            $transactionOpen = false;

            // Dispatch REST vers la file centralisée d'orchestrator
            $dispatched = $this->orchestratorQueue->dispatch('lab', [
                'job' => 'profile',
                'category' => 'Analyse',
                'label' => trim(trim((string)($song['title'] ?? '')) . ' — ' . trim((string)($song['artist'] ?? '')), ' —'),
                'analysis_job_id' => $jobId,
                'scientific_run_id' => $runId,
                'song_id' => (int)$song['id'],
                // R4B1: no physical path or LAB-private request in the global FIFO.
                'audio_sha256' => (string)$song['audio_sha256'],
            ]);

            // The global FIFO is authoritative: a successful HTTP call alone is
            // not proof that Orchestrator admitted the job.
            $queueId = (int)($dispatched['queue_id'] ?? 0);
            if ($queueId <= 0 || !in_array((string)($dispatched['status'] ?? ''), ['waiting', 'progressing'], true)) {
                throw new \RuntimeException('profile_global_admission_not_confirmed');
            }
            // Preserve the global identity before returning to the caller.
            // No automatic re-dispatch on failure: a partial admission requires
            // explicit reconciliation by an authenticated REST workflow.
            $request['orchestrator_queue_id'] = $queueId;
            $update = $pdo->prepare("UPDATE analysis_jobs SET request_json=?,updated_at=? WHERE id=? AND kind='profile' AND dispatch_owner='lab'");
            $update->execute([
                json_encode($request, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
                gmdate('c'), $jobId,
            ]);
            if ($update->rowCount() !== 1) {
                // The worker may already have claimed the record after the global
                // dispatch: the Orchestrator FIFO is authoritative, so a zero-row
                // CAS here is not an error and never a reason to relaunch.
                error_log('EZS_PROFILE_ADMISSION_LOCAL_LINK_SKIPPED job='.$jobId.' queue='.$queueId.' (already claimed)');
            }
            $this->runs->setLabel($runId, 'orchestrator_queue_id', (string)$queueId);
            return [
                'job_id' => $jobId,
                'run_id' => $runId,
                'queue_id' => $queueId,
                'created' => true,
            ];
        } catch (\Throwable $error) {
            if ($transactionOpen) $pdo->exec('ROLLBACK');
            throw $error;
        }
    }

    public function cancelInOrchestrator(array $job): void
    {
        $runId = (int)($job['scientific_run_id'] ?? 0);
        $queueId = 0;
        if ($runId > 0) {
            $labels = $this->runs->labels($runId);
            $queueId = (int)($labels['orchestrator_queue_id'] ?? 0);
        }
        if ($queueId <= 0 && !empty($job['request_json'])) { $rq = json_decode((string)$job['request_json'], true); $queueId = (int)($rq['orchestrator_queue_id'] ?? 0); }
        // A missing foreign queue ID must be reconciled via authenticated REST,
        // never by opening the Orchestrator private SQLite database.
        if ($queueId <= 0) {
            throw new \RuntimeException('profile_cancel_global_queue_id_unresolved');
        }
        $this->orchestratorQueue->cancel($queueId);
    }

public function lifecycleSubject(string $localStatus): JobQueue
    {
        $mapped = match ($localStatus) {
            'queued', 'waiting' => JobQueue::STATUS_WAITING,
            'running', 'progressing' => JobQueue::STATUS_PROGRESSING,
            'cancelling' => JobQueue::STATUS_CANCELLING,
            'cancelled' => JobQueue::STATUS_CANCELLED,
            'completed', 'failed', 'error', 'ended' => JobQueue::STATUS_ENDED,
            default => JobQueue::STATUS_WAITING,
        };
        return (new JobQueue('lab', []))->setStatus($mapped);
    }

    public function canTransition(string $localStatus, string $transition): bool
    {
        return $this->jobLifecycleStateMachine->can($this->lifecycleSubject($localStatus), $transition);
    }

    /** One durable FIFO ordering across PROFILE and Assistant. Other LAB phases remain untouched. */
    public static function headSql(): string
    {
        return "SELECT id,kind,scientific_run_id FROM analysis_jobs
            WHERE status='queued' AND dispatch_owner='lab'
            AND kind IN ('profile','assistant.profile.review')
            ORDER BY created_at ASC,id ASC LIMIT 1";
    }

    public static function activeSql(): string
    {
        return "SELECT COUNT(*) FROM analysis_jobs WHERE status IN ('running','cancelling')
            AND dispatch_owner='lab'
            AND kind IN ('profile','assistant.profile.review')";
    }

    public function head(): ?array
    {
        $row = $this->db->pdo()->query(self::headSql())->fetch(\PDO::FETCH_ASSOC);
        return $row ?: null;
    }

    public function hasActive(): bool
    {
        return (int)$this->db->pdo()->query(self::activeSql())->fetchColumn() > 0;
    }
}
