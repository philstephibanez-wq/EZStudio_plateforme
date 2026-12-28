<?php

declare(strict_types=1);

namespace Ezs\Web\Module\Coordination\Controller;

use App\Queue\JobStateBadge;
use App\Service\QueueDatabase;
use Ezs\Web\Module\Infrastructure\Controller\DevLocalAccess;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Snapshot UNIQUE de la FIFO (source de vérité job_queue), avec mapping d'état
 * canonical (App\Queue\JobStateBadge) partagé admin / lab.
 * Lecture seule, loopback uniquement (appel serveur interne lab -> orchestrator).
 */
final class QueueSnapshotController
{
    use DevLocalAccess;

    #[Route('/api/v2/queue/snapshot', name: 'ezs_v2_queue_snapshot', methods: ['GET'])]
    public function index(Request $request, QueueDatabase $queueDb): JsonResponse
    {
        if (!self::allowedRequest($request)) {
            return new JsonResponse(['error' => 'forbidden'], 403, ['Cache-Control' => 'no-store']);
        }

        $pdo = $queueDb->pdo();
        $rows = $pdo->query(
            "SELECT id, source, status, progress, has_error, error_message, attempts, worker_pid, payload, created_at, updated_at
             FROM job_queue ORDER BY created_at ASC, id ASC"
        )->fetchAll(\PDO::FETCH_ASSOC);

        $jobs = [];
        $counts = ['waiting' => 0, 'running' => 0, 'done' => 0, 'ko' => 0, 'cancelled' => 0, 'unknown' => 0];
        foreach ($rows as $row) {
            $state = JobStateBadge::mapRow($row);
            $counts[$state['key']] = ($counts[$state['key']] ?? 0) + 1;
            $payload = json_decode((string) $row['payload'], true);
            $jobs[] = [
                'id' => (int) $row['id'],
                'source' => (string) $row['source'],
                'type' => (string) ($payload['job'] ?? $payload['type'] ?? $payload['phase'] ?? ''),
                'song_id' => isset($payload['song_id']) ? (int) $payload['song_id'] : null,
                'status' => (string) $row['status'],
                'progress' => (int) $row['progress'],
                'attempts' => (int) $row['attempts'],
                'error' => $row['error_message'],
                'created_at' => $row['created_at'],
                'updated_at' => $row['updated_at'],
                'state' => $state,
            ];
        }

        return new JsonResponse([
            'schema' => 'ezs.queue.snapshot.v1',
            'captured_utc' => gmdate('c'),
            'counts' => $counts,
            'jobs' => $jobs,
        ], 200, ['Cache-Control' => 'no-store']);
    }
}
