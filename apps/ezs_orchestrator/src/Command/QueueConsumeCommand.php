<?php

declare(strict_types=1);

namespace Ezs\Web\Command;

use App\Entity\JobQueue;
use App\Service\QueueManager;
use App\Service\EzsFifoTrace;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

#[AsCommand(
    name: 'orchestrator:queue:consume',
    description: 'Ordonnanceur global agnostique : FIFO unique (pending/running/completed/failed).'
)]
final class QueueConsumeCommand extends Command
{
    public function __construct(
        private readonly QueueManager $queueManager,
        private readonly \App\Service\QueueCancellationRecovery $cancellationRecovery,
        private readonly \App\Service\QueueWaitingCancellation $waitingCancellation,
        private readonly \App\Service\ProfileRetryRecovery $profileRetryRecovery,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('seal-interrupted', null, InputOption::VALUE_NONE, 'Cloture KO sans execution')
            ->addOption('drain', null, InputOption::VALUE_NONE, 'Dépile tous les jobs en attente puis quitte')
            ->addOption('loop', null, InputOption::VALUE_NONE, 'Reste actif en boucle de scrutation');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if ($this->getApplication()?->getKernel()?->getEnvironment() === 'test' || \App\Service\QueueBarrierPaths::isTest()) {
            $output->writeln('TEST_CONSUMER_DISABLED: use isolated service tests');
            return Command::FAILURE;
        }
        $platformRoot = dirname(__DIR__, 4);
        $lockFile = $platformRoot . '/var/orchestrator_queue_consumer' . (($this->getApplication()?->getKernel()?->getEnvironment() === 'test') ? '_test' : '') . '.lock';
        if (!is_dir(dirname($lockFile))) {
            mkdir(dirname($lockFile), 0775, true);
        }

        $lock = fopen($lockFile, 'c+');
        if (!is_resource($lock) || !flock($lock, LOCK_EX | LOCK_NB)) {
            $output->writeln('
<
comment>Consumer already running.
<
/comment>');
            return Command::SUCCESS;
        }

        $loop = (bool) $input->getOption('loop');
        $drain = (bool) $input->getOption('drain');

        try {
            // Explicitly stopped cancellations are reconciled under the unique consumer lock.
            // Unclassified interrupted jobs remain KO; only explicit transient PROFILE faults are eligible.
            $this->queueManager->recoverInterruptedJobs();
            if ($input->getOption('seal-interrupted')) return Command::SUCCESS;
            do {
                if (!$this->cancellationRecovery->reconcile($platformRoot)) {
                    if (!$loop) return Command::FAILURE;
                    usleep(2_000_000);
                    continue;
                }
                if (!$this->waitingCancellation->reconcile()) {
                    if (!$loop) return Command::FAILURE;
                    usleep(2_000_000);
                    continue;
                }
                $autoWaiting = $this->profileRetryRecovery->tick($platformRoot);
                $job = $this->queueManager->claimNextWaiting();
                if ($job === null) {
                    if ($loop || ($drain && $autoWaiting)) {
                        usleep($autoWaiting ? 2_000_000 : 500_000);
                        continue;
                    }
                    if ($drain && is_file(\App\Service\QueueBarrierPaths::pause($platformRoot))) return Command::FAILURE;
                    break;
                }

                $id = (int) $job->getId();
                $source = $job->getSource();
                $identity = $job->getPayload();
                EzsFifoTrace::log('E2E_GLOBAL_CLAIM', [
                    'global_job_id'=>$id,'source'=>$source,'attempt'=>(int)$job->getAttempts(),
                    'run_id'=>(int)($identity['scientific_run_id'] ?? $identity['run_id'] ?? 0),
                    'local_job_id'=>(int)($identity['analysis_job_id'] ?? $identity['job_id'] ?? 0),
                    'phase'=>(string)($identity['job'] ?? 'unknown')
                ]);
                $output->writeln(sprintf('
<
info>[Job #%d]
<
/info> progressing (actor=%s, attempt=%d)', $id, $source, $job->getAttempts()));

                try {
                    EzsFifoTrace::log('E2E_DISPATCH_START',['global_job_id'=>$id,'source'=>$source]);
                    $this->dispatchToActor($job, $platformRoot, $output);
                    EzsFifoTrace::log('E2E_DISPATCH_RETURN',['global_job_id'=>$id,'source'=>$source]);
                    $terminal = $this->queueManager->markCompletedIfActive($id);
                    if (!$terminal instanceof JobQueue || !$terminal->isTerminal()) {
                        throw new \RuntimeException('queue_success_terminal_commit_missing');
                    }
                    if ($terminal->hasError() || $terminal->getStatus() !== JobQueue::STATUS_ENDED) {
                        // A worker may already have finalized a failed job via REST.
                        // Never overwrite or announce that failure as a success.
                        throw new \RuntimeException('queue_worker_already_failed');
                    }
                    // EZS_FIFO_ACTIVE_RETRY_R1B: a successful retry releases the
                    // exact blocker. The next normal claim remains FIFO ordered.
                    $pausePath = \App\Service\QueueBarrierPaths::pause($platformRoot);
                    if (is_file($pausePath)) {
                        $pauseRaw = @file_get_contents($pausePath);
                        $pause = is_string($pauseRaw) ? json_decode($pauseRaw, true) : null;
                        if (!is_array($pause) || ($pause['schema'] ?? null) !== 'ezs.queue.pause_on_ko.v1'
                            || !is_int($pause['global_job_id'] ?? null)) {
                            throw new \RuntimeException('queue_pause_invalid_after_retry');
                        }
                        if ($pause['global_job_id'] === $id && !@unlink($pausePath)) {
                            throw new \RuntimeException('queue_pause_release_failed');
                        }
                    }
                    EzsFifoTrace::log('E2E_GLOBAL_TERMINAL',['global_job_id'=>$id,'source'=>$source,'result'=>'completed']);
                    $output->writeln(sprintf('
<
info>[Job #%d]
<
/info> ended (OK)', $id));
                } catch (\Throwable $e) {
                    $code = preg_match('/^[A-Za-z0-9_.:-]{1,95}$/D',$e->getMessage()) ? $e->getMessage() : 'exception_message_redacted';
                    EzsFifoTrace::log('E2E_GLOBAL_FAILED',['global_job_id'=>$id,'source'=>$source,'reason'=>$code,'exception'=>get_class($e)]);
                    // EZS_QUEUE_STOP_ON_KO_R1: persist a fail-closed barrier BEFORE
                    // freeing the global active slot. Never terminate the active
                    // worker; runSubprocess() has already waited for its exit.
                    $pausePath = \App\Service\QueueBarrierPaths::pause($platformRoot);
                    $pauseRecord = json_encode(['schema'=>'ezs.queue.pause_on_ko.v1',
                        'global_job_id'=>$id, 'reason'=>$code,
                        'at_utc'=>gmdate('c')], JSON_THROW_ON_ERROR);
                    if (!is_file($pausePath)) {
                        $tempPause = $pausePath . '.' . getmypid() . '.tmp';
                        if (file_put_contents($tempPause, $pauseRecord . "\n", LOCK_EX) === false
                            || !rename($tempPause, $pausePath)) {
                            throw new \RuntimeException('queue_ko_pause_persist_failed', 0, $e);
                        }
                    }
                    $terminal = $this->queueManager->markEnded($id, true, $code);
                    if (!$terminal instanceof JobQueue || !$terminal->isTerminal()) {
                        // Fail closed: never claim another job while this one might
                        // still own the unique global running slot.
                        throw new \RuntimeException('queue_failed_terminal_commit_missing', 0, $e);
                    }
                    if (!$terminal->hasError() && $terminal->getStatus() !== JobQueue::STATUS_CANCELLED) {
                        throw new \RuntimeException('queue_failed_terminal_state_invalid', 0, $e);
                    }
                    $output->writeln(sprintf('
<
error>[Job #%d] ended (KO): %s
<
/error>', $id, $e->getMessage()));
                    // EZS_QUEUE_CONSUMER_STAY_ALIVE_ON_KO_R1C: the persistent
                    // --loop stays alive; --drain waits only for bounded eligible PROFILE recovery.
                    // The existing barrier remains authoritative for every claim.
                    if (!$loop && !$drain) { return Command::FAILURE; }
                }
            } while ($loop || $drain);
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }

        return Command::SUCCESS;
    }

    private function dispatchToActor(JobQueue $job, string $platformRoot, OutputInterface $output): void
    {
        $id = (int) $job->getId();
        $source = $job->getSource();
        $payload = $job->getPayload();
        $type = (string) ($payload['job'] ?? $payload['type'] ?? '');

        if ($type === 'healthcheck') {
            $this->queueManager->updateProgress($id, 100);
            return;
        }

        $php = \Shared\Runtime\PhpCli::resolve();
        $python = is_file('H:/Python/pythoncore-3.14-64/python.exe') ? 'H:/Python/pythoncore-3.14-64/python.exe' : 'python';
        $internalToken = (string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: '');
        $baseUrl = (string) ($_ENV['ORCHESTRATOR_BASE_URL'] ?? $_SERVER['ORCHESTRATOR_BASE_URL'] ?? 'https://orchestrator.ezstudio.local:8000');

        // Former expertise jobs must fail closed; never launch a legacy worker.
        if ($source === 'assistant' && in_array($type, ['profile.review', 'profile.direct_research'], true)) {
            throw new \RuntimeException('expertise_locale_suspendue');
        }

        if ($source === 'lab' && $type === 'profile_gemini') {
            $this->runSubprocess($id, [$php, $platformRoot.'/bin/console', 'lab:profile:expertise-job',
                (string) $id, (string) ($payload['song_id'] ?? 0), (string) ($payload['run_id'] ?? 0),
                (string) ($payload['prompt_revision_id'] ?? 0), !empty($payload['force']) ? '1' : '0'], $platformRoot, [
                    'APP_ID' => 'ezs_lab', 'ORCHESTRATOR_JOB_ID' => (string) $id,
                    'ORCHESTRATOR_BASE_URL' => $baseUrl, 'EZS_QUEUE_INTERNAL_TOKEN' => $internalToken,
                ], 620, $output);
            return;
        }

        // Rapprochement automatique après expertise persistée : job FIFO séparé, exécuté
        // par la commande lab dédiée (données déjà persistées, aucun appel API).
        if ($source === 'lab' && $type === 'profile_rapprochement') {
            $this->runSubprocess($id, [$php, $platformRoot.'/bin/console', 'lab:profile:rapprochement-job',
                (string) $id, (string) ($payload['song_id'] ?? 0), (string) ($payload['run_id'] ?? 0),
                (string) ($payload['expertise_run_id'] ?? 0)], $platformRoot, [
                    'APP_ID' => 'ezs_lab', 'ORCHESTRATOR_JOB_ID' => (string) $id,
                    'ORCHESTRATOR_BASE_URL' => $baseUrl, 'EZS_QUEUE_INTERNAL_TOKEN' => $internalToken,
                ], 120, $output);
            return;
        }

        // Expertise locale mistral : exécutée par le script lab dédié, pilotée par la FIFO.
        // Le chemin de la BDD lab arrive dans le payload (fourni par le lab) : l'orchestrateur
        // ne référence jamais directement la base lab (EZS-GATE-004).
        if ($source === 'lab' && $type === 'profile_mistral') {
            $labDb = (string) ($payload['database'] ?? '');
            if ($labDb === '') {
                $this->queueManager->markEnded($id, false, 'payload sans chemin de base lab (database)');
                return;
            }
            $this->runSubprocess($id, [$python, $platformRoot.'/apps/ezs_lab/scripts/profile-mistral-local.py',
                '--database', $labDb,
                '--song', (string) ($payload['song_id'] ?? 0), '--run', (string) ($payload['run_id'] ?? 0)], $platformRoot, [
                    'APP_ID' => 'ezs_lab', 'ORCHESTRATOR_JOB_ID' => (string) $id,
                    'ORCHESTRATOR_BASE_URL' => $baseUrl, 'EZS_QUEUE_INTERNAL_TOKEN' => $internalToken,
                    'PYTHONUTF8' => '1', 'PYTHONIOENCODING' => 'utf-8',
                ], 900, $output);
            return;
        }

        if ($source === 'lab') {
            if ($type === 'profile') {
                $analysisJobId = (int) ($payload['analysis_job_id'] ?? $payload['job_id'] ?? 0);
                $cmd = [$php, $platformRoot . '/bin/console', 'lab:profile:once', '--apply', '--orchestrator-job-id=' . $id];
                if ($analysisJobId > 0) { $cmd[] = '--job-id=' . $analysisJobId; } if ($this->getApplication()?->getKernel()?->getEnvironment() === 'test') { $cmd[] = '--env=test'; }
                $this->runSubprocess($id, $cmd, $platformRoot, ['APP_ID' => 'ezs_lab', 'ORCHESTRATOR_JOB_ID' => (string) $id, 'ORCHESTRATOR_BASE_URL' => $baseUrl, 'EZS_QUEUE_INTERNAL_TOKEN' => (string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: ''), 'EZS_QUEUE_INTERNAL_TOKEN' => (string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: '')], 1800, $output);
                return;
            }
            if (in_array($type, ['stems', 'chords'], true)) {
                $labRoot = $platformRoot . '/apps/ezs_lab';
                $analysisJobId = (int) ($payload['analysis_job_id'] ?? 0);
                if ($analysisJobId < 1) {
                    throw new \RuntimeException('lab_worker_job_identity_missing');
                }
                // Orchestrator knows only the LAB job identity; the LAB actor owns resource resolution.
                $cmd = [$php,$platformRoot.'/bin/console','lab:analysis:global-worker',
                    '--job-id='.$analysisJobId];
                $this->runSubprocess($id, $cmd, $platformRoot, ['APP_ID' => 'ezs_lab', 'EZSTUDIO_DEP_ROOT' => $platformRoot . '/var/runtime/deps', 'ORCHESTRATOR_JOB_ID' => (string) $id, 'ORCHESTRATOR_BASE_URL' => $baseUrl, 'EZS_QUEUE_INTERNAL_TOKEN' => (string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: ''), 'EZS_QUEUE_INTERNAL_TOKEN' => (string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: '')], 3600, $output);
                return;
            }
        }

        throw new \RuntimeException(sprintf('unsupported_actor_dispatch:%s', $source));
    }

    /** @param list
<
string> $command @param array
<
string,string> $env */
    private function runSubprocess(int $queueJobId, array $command, string $cwd, array $env, int $timeout, OutputInterface $output): void
    {
        if (in_array('lab:profile:expertise-job', $command, true)) {
            [$exitCode, $reason] = self::superviseProfileR2($command, $cwd, $env, $timeout,
                function (int $pid) use ($queueJobId): void {
                    $this->queueManager->attachWorkerPid($queueJobId, $pid);
                    EzsFifoTrace::log('E2E_CHILD_SPAWN', ['global_job_id'=>$queueJobId,'result'=>'spawned']);
                },
                static function () use ($queueJobId): void {
                    EzsFifoTrace::log('E2E_PROFILE_HEARTBEAT_R2', ['global_job_id'=>$queueJobId,'state'=>'progressing']);
                });
            EzsFifoTrace::log('E2E_CHILD_EXIT', ['global_job_id'=>$queueJobId,'exit_code'=>$exitCode,'reason'=>$reason]);
            if ($exitCode !== 0) throw new \RuntimeException($reason ?? ('subprocess_exit_'.$exitCode));
            return;
        }
        $process = new Process($command, $cwd, $env);
        $process->setTimeout($timeout);
        $process->start();
        $pid = $process->getPid();
        EzsFifoTrace::log('E2E_CHILD_SPAWN',['global_job_id'=>$queueJobId,'result'=>'spawned']);
        if (is_int($pid) && $pid > 0) { $this->queueManager->attachWorkerPid($queueJobId, $pid); }
        // EZS_QUEUE_ASSISTANT_DIAGNOSTIC_R1D: keep only sanitized QUEUE_ERROR
        // fragments; the worker's raw stdout/stderr is never stored in the queue.
        $queueErrorLine = null;
        $queueLineBuffer = ['out' => '', 'err' => ''];
        $process->wait(static function (string $type, string $buffer) use ($output,$queueJobId,&$queueErrorLine,&$queueLineBuffer): void {
            // Child output is drained; only sanitized markers are journalled.
            $channel = $type === Process::ERR ? 'err' : 'out';
            $complete = preg_split('/\r?\n/', $queueLineBuffer[$channel] . $buffer);
            $queueLineBuffer[$channel] = (string) array_pop($complete);
            // Bound the incomplete line even if a misbehaving child never emits LF.
            if (strlen($queueLineBuffer[$channel]) > 2048) { $queueLineBuffer[$channel] = ''; }
            foreach ($complete as $completeLine) {
                $safe = self::safeQueueErrorDiagnostic($completeLine);
                if ($safe !== null) { $queueErrorLine = $safe; }
            }
            foreach (preg_split('/\r?\n/', $buffer) as $line) {
                // Only stable diagnostic markers, never raw argv, paths, exception bodies or tokens.
                if (preg_match('/\b(PROFILE_[A-Z0-9_]{4,90}|(?:[A-Z]+_){1,}[A-Z0-9_]{3,90})\b/', $line, $match)) {
                    EzsFifoTrace::log('E2E_CHILD_MARKER',['global_job_id'=>$queueJobId,'marker'=>$match[1]]);
                }
            }
        });
        // The last output fragment may not end in a newline.
        foreach ($queueLineBuffer as $lastLine) {
            $safe = self::safeQueueErrorDiagnostic($lastLine);
            if ($safe !== null) { $queueErrorLine = $safe; }
        }
        $exitCode = (int) ($process->getExitCode() ?? -1);
        EzsFifoTrace::log('E2E_CHILD_EXIT',['global_job_id'=>$queueJobId,'exit_code'=>$exitCode]);
        if (!$process->isSuccessful()) {
            // Keep the canonical subprocess exit code; append only a sanitized
            // reason if the Assistant explicitly emitted a QUEUE_ERROR line.
            $reason = sprintf('subprocess_exit_%d', $exitCode);
            if ($queueErrorLine !== null) {
                EzsFifoTrace::log('E2E_CHILD_SAFE_QUEUE_ERROR', [
                    'global_job_id' => $queueJobId,
                    'exit_code' => $exitCode,
                    'diagnostic' => $queueErrorLine,
                ]);
                $reason .= ' | ' . $queueErrorLine;
            }
            throw new \RuntimeException($reason);
        }
    }

    // R2: direct process supervision for PROFILE expertise only. No pipe callback.
    private static function superviseProfileR2(array $command, string $cwd, array $env, int $timeout, callable $onPid, callable $heartbeat): array
    {
        $out = tmpfile();
        $err = tmpfile();
        if (!is_resource($out) || !is_resource($err)) {
            if (is_resource($out)) fclose($out);
            if (is_resource($err)) fclose($err);
            throw new \RuntimeException('profile_temp_open_failed');
        }
        $proc = null;
        $pid = 0;
        $exit = -1;
        try {
            $proc = proc_open($command, [0 => ['file', PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null', 'r'], 1 => $out, 2 => $err], $pipes, $cwd, array_replace(getenv(), $env), ['bypass_shell'=>true]);
            if (!is_resource($proc)) throw new \RuntimeException('profile_spawn_failed');
            $state = proc_get_status($proc);
            $pid = (int)$state['pid'];
            $onPid($pid);
            $start = hrtime(true);
            $next = 0;
            while ($state['running']) {
                $elapsed = (hrtime(true)-$start)/1e9;
                if ($elapsed >= $timeout) throw new \RuntimeException('profile_supervision_timeout');
                if ($elapsed >= $next) { $heartbeat(); $next = $elapsed+15; }
                usleep(100000);
                $state = proc_get_status($proc);
            }
            $exit = (int)$state['exitcode'];
            $closed = proc_close($proc);
            $proc = null;
            if ($exit < 0) $exit = $closed;
            // Never propagate raw output. Inspect bounded tails for explicit diagnostic only.
            $safe = null;
            foreach ([$out,$err] as $stream) {
                $size = fstat($stream)['size'];
                fseek($stream, max(0,$size-65536));
                foreach (preg_split('/\r?\n/', (string)stream_get_contents($stream,65536)) as $line) {
                    if (preg_match('/\AQUEUE_ERROR ProfileExpertise: (profile_[a-z0-9_]{1,90})\z/D', trim($line), $m)) $safe=$m[1];
                }
            }
            return [$exit,$safe];
        } finally {
            if (is_resource($proc)) {
                $state=proc_get_status($proc);
                if ($state['running']) {
                    if (PHP_OS_FAMILY === 'Windows' && $pid > 0) {
                        // Numeric PID obtained from the owned process; no user-controlled shell text.
                        @exec('taskkill /PID '.(int)$pid.' /T /F >NUL 2>&1');
                    }
                    @proc_terminate($proc,9);
                }
                proc_close($proc);
            }
            fclose($out);
            fclose($err);
        }
    }

    /** Strict allowlist: diagnostic identity without raw HTTP bodies, URLs or secrets. */
    private static function safeQueueErrorDiagnostic(string $line): ?string
    {
        $line = trim($line);
        if (!preg_match('/\AQUEUE_ERROR ([A-Za-z][A-Za-z0-9_]{0,63}):[ ]*(.*)\z/D', $line, $match)) {
            return null;
        }
        $type = $match[1];
        $detail = trim($match[2]);
        // Stable worker codes; never copy arbitrary free-form exception text.
        $knownCode = preg_match('/\A(?:orchestrator_|one_shot_|lab_|queue_|assistant_|expertise_|profile_|invalid_|missing_)[a-z0-9_]{1,90}\z/D', $detail) === 1;
        $httpStatus = preg_match('/\AHTTP Error [1-5][0-9]{2}(?:: [A-Za-z ]{1,40})?\z/D', $detail) === 1;
        $safeDetail = ($knownCode || $httpStatus) && !preg_match('/[A-Za-z0-9]{24,}/', $detail)
            ? $detail : 'detail_redacted';
        return 'QUEUE_ERROR ' . $type . ': ' . $safeDetail;
    }
}
