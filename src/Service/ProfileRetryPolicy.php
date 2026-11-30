<?php
declare(strict_types=1);
namespace App\Service;

use App\Entity\JobQueue;

/** Existing persistent KO barrier is the only circuit; attempts live in job_queue. */
final class ProfileRetryPolicy
{
    public const MAX_ATTEMPTS = 3; // initial + at most two automatic re-executions
    public const WINDOW = 600;
    private const TRANSIENT = [
        'profile_search_timeout', 'profile_search_http_500', 'profile_search_http_502',
        'profile_search_http_503', 'profile_search_http_504', 'profile_search_server_error',
        'profile_search_internal_error',
    ];

    public static function eligible(JobQueue $job, array $barrier, int $now): bool
    {
        $payload = $job->getPayload();
        $updated = $job->getUpdatedAt()?->getTimestamp();
        $attempt = $job->getAttempts();
        return ($barrier['schema'] ?? null) === 'ezs.queue.pause_on_ko.v1'
            && ($barrier['global_job_id'] ?? null) === $job->getId()
            && in_array($barrier['reason'] ?? null, self::TRANSIENT, true)
            && $job->getSource() === 'lab' && ($payload['job'] ?? null) === 'profile_chatgpt'
            && (int)($payload['song_id'] ?? 0) > 0 && (int)($payload['run_id'] ?? 0) > 0
            && (int)($payload['prompt_revision_id'] ?? 0) > 0
            && $job->getStatus() === JobQueue::STATUS_ENDED && $job->hasError()
            && $job->getWorkerPid() === null
            && in_array($job->getErrorMessage(), self::TRANSIENT, true)
            && $attempt >= 1 && $attempt < self::MAX_ATTEMPTS
            && $updated !== null && $now >= $updated && $now - $updated < self::WINDOW;
    }

    /** Wall-clock slots: no generation in the open state. No catch-up burst. */
    public static function slot(JobQueue $job, int $now): int
    {
        $updated = $job->getUpdatedAt()?->getTimestamp();
        if ($updated === null || $now < $updated || $now-$updated >= self::WINDOW) return 0;
        $age = $now-$updated;
        $scale = $job->getAttempts() === 1 ? 1 : 2;
        $slot = 0;
        foreach ([30,90,210,450] as $i=>$seconds) {
            if ($age >= $seconds*$scale) $slot = $i+1;
        }
        return $slot;
    }
}
