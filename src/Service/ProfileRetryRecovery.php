<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\JobQueue;
use Symfony\Component\Process\Process;

/** Called only by the existing consumer under its singleton lock. */
final class ProfileRetryRecovery
{
    private ?string $lastProbe = null;
    private ?string $blocked = null;

    public function __construct(
        private readonly QueueManager $queueManager,
        private readonly JobRetryCoordinator $coordinator,
    ) {}

    /** True means drain should remain alive, not that any job may bypass the barrier. */
    public function tick(string $root, ?callable $probe = null, ?int $clock = null): bool
    {
        $now = $clock ?? time();
        $path = QueueBarrierPaths::pause($root);
        if (!is_file($path)) { $this->lastProbe = $this->blocked = null; return false; }
        $raw = @file_get_contents($path);
        $barrier = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($barrier) || !is_int($barrier['global_job_id'] ?? null) || $barrier['global_job_id'] < 1) return false;
        $id = $barrier['global_job_id'];
        $job = $this->queueManager->findForStoppedCancellation($id); // existing exact identity read, no mutation
        if (!$job instanceof JobQueue || !ProfileRetryPolicy::eligible($job, $barrier, $now)) return false;
        $attempt = $job->getAttempts();
        $key = $id.':'.$attempt.':'.$job->getUpdatedAt()->getTimestamp();
        if ($this->blocked === $key) return false;
        $slot = ProfileRetryPolicy::slot($job, $now);
        if ($slot === 0 || $this->lastProbe === $key.':'.$slot) return true;
        $this->lastProbe = $key.':'.$slot;
        try {
            $outcome = $probe !== null ? $probe() : self::probe($root);
        } catch (\Throwable) { $outcome = 'unavailable'; }
        if ($outcome === 'blocked') {
            $this->blocked = $key;
            EzsFifoTrace::log('EZS_PROFILE_AUTO_RETRY_BLOCKED', ['global_job_id'=>$id,'attempt'=>$attempt]);
            return false;
        }
        if ($outcome !== 'ready') return true;
        // Re-read and validate under the existing retry lock; a manual retry may have won meanwhile.
        try {
            $result = $this->coordinator->retry($id, $attempt);
            if (($result['ok'] ?? false) === true) {
                EzsFifoTrace::log('EZS_PROFILE_AUTO_RETRY_ACCEPTED', ['global_job_id'=>$id,'attempt'=>$attempt]);
                return true;
            }
        } catch (\Throwable) { /* do not release the KO barrier */ }
        return true;
    }

    private static function probe(string $root): string
    {
        $python = getenv('EZS_CHATGPT_PYTHON') ?: ($_SERVER['EZS_CHATGPT_PYTHON'] ?? $_ENV['EZS_CHATGPT_PYTHON'] ?? '');
        if (!$python || !is_file($python)) $python = is_file('H:/Python/pythoncore-3.14-64/python.exe') ? 'H:/Python/pythoncore-3.14-64/python.exe' : 'python';
        $script = $root.'/apps/ezs_lab/scripts/profile-retry-probe.py';
        $process = new Process([$python, '-X', 'utf8', '-B', $script], dirname($script));
        $process->setTimeout(25);
        $process->run();
        $code = $process->getExitCode();
        return $code === 0 && trim($process->getOutput()) === 'EZS_PROBE_READY' ? 'ready' : ($code === 3 ? 'blocked' : 'unavailable');
    }
}
