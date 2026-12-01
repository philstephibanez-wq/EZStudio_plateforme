<?php

declare(strict_types=1);

namespace Ezs\Web\Module\Coordination\Controller;

use Ezs\Web\Module\Coordination\ExecutorOwnershipRegistry;
use Ezs\Web\Module\Coordination\GlobalQueueLocation;
use Ezs\Web\Module\Coordination\GlobalQueueStore;
use Ezs\Web\Module\Coordination\QueueExecutorAccess;
use Ezs\Web\Module\Coordination\QueueExecutorProtocol;
use Ezs\Web\Module\Coordination\QueueResultReceipt;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Gated executor protocol: claim, heartbeat, attested finish and ownership
 * register — one controller, one trust boundary (executor credential + loopback).
 * No scheduler, child process or success callback.
 */
final class QueueExecutorController
{
    use JsonReply;

    #[Route('/api/v2/queue/executor/claim', name: 'ezs_queue_executor_claim', methods: ['POST'])]
    public function claim(Request $request): JsonResponse
    {
        $auth = $this->authorize($request);
        if ($auth !== null) {
            return $auth;
        }
        try {
            $data = QueueExecutorProtocol::claimInput(self::body($request));
        } catch (\InvalidArgumentException|\JsonException $e) {
            return self::reply(['error' => 'invalid_executor_envelope'], 422);
        }
        try {
            $job = QueueExecutorProtocol::claim(new GlobalQueueStore(GlobalQueueLocation::path()), $data);
            return self::reply(['schema' => 'ezs.queue.executor.v1', 'job' => $job], 200);
        } catch (\Throwable) {
            return self::reply(['error' => 'queue_unavailable'], 503);
        }
    }

    #[Route('/api/v2/queue/executor/heartbeat', name: 'ezs_queue_executor_heartbeat', methods: ['POST'])]
    public function heartbeat(Request $request): JsonResponse
    {
        $auth = $this->authorize($request);
        if ($auth !== null) {
            return $auth;
        }
        try {
            $data = QueueExecutorProtocol::heartbeatInput(self::body($request));
        } catch (\InvalidArgumentException|\JsonException $e) {
            return self::reply(['error' => 'invalid_executor_envelope'], 422);
        }
        try {
            $beat = QueueExecutorProtocol::heartbeat(new GlobalQueueStore(GlobalQueueLocation::path()), $data);
            return self::reply(['schema' => 'ezs.queue.executor.v1', 'heartbeat' => $beat]);
        } catch (\DomainException|\InvalidArgumentException) {
            return self::reply(['error' => 'lease_not_current'], 409);
        } catch (\Throwable) {
            return self::reply(['error' => 'queue_unavailable'], 503);
        }
    }

    #[Route('/api/v2/queue/executor/finish', name: 'ezs_queue_executor_finish', methods: ['POST'])]
    public function finish(Request $request): JsonResponse
    {
        if (!QueueExecutorAccess::enabled()) {
            return self::reply(['error' => 'executor_api_disabled'], 404);
        }
        if (!in_array((string) $request->server->get('REMOTE_ADDR', ''), ['127.0.0.1', '::1'], true)) {
            return self::reply(['error' => 'local_access_only'], 403);
        }
        if (!QueueExecutorAccess::authorized($request->headers->get('Authorization'))) {
            return self::reply(['error' => 'unauthorized'], 401);
        }
        $secret = self::attestationSecret();
        if (strlen($secret) < 32 || strlen($secret) > 256) {
            return self::reply(['error' => 'persistence_attestation_not_configured'], 503);
        }
        try {
            $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
            if (preg_match('~^application/json(?:\s*;|\s*$)~', $contentType) !== 1) {
                throw new \InvalidArgumentException('json_required');
            }
            $raw = $request->getContent();
            if (strlen($raw) > 2048) {
                throw new \InvalidArgumentException('payload_too_large');
            }
            $decoded = json_decode($raw, true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new \InvalidArgumentException('object_required');
            }
            $data = QueueResultReceipt::parse($decoded);
        } catch (\InvalidArgumentException|\JsonException) {
            return self::reply(['error' => 'invalid_result_envelope'], 422);
        }
        try {
            $store = new GlobalQueueStore(GlobalQueueLocation::path());
            $current = $store->byId($data['job_id']);
            if ($current === null || $current['state'] !== 'running'
                || (int) $current['claim_generation'] !== $data['claim_generation']
                || !hash_equals((string) $current['lease_token'], $data['lease_token'])) {
                return self::reply(['error' => 'lease_not_current'], 409);
            }
            if (!QueueResultReceipt::verify($data, $current, $secret)) {
                return self::reply(['error' => 'invalid_persistence_attestation'], 422);
            }
            $store->finish($data['job_id'], $data['lease_token'], $data['receipt']['result'] === 'completed');
            return self::reply([
                'schema' => 'ezs.queue.executor.finish.v1',
                'job_id' => $data['job_id'],
                'state' => $data['receipt']['result'],
            ]);
        } catch (\DomainException) {
            return self::reply(['error' => 'lease_not_current'], 409);
        } catch (\Throwable) {
            return self::reply(['error' => 'queue_unavailable'], 503);
        }
    }

    #[Route('/api/v2/queue/executor/ownership', name: 'ezs_queue_executor_ownership', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        if (!QueueExecutorAccess::enabled()) {
            return self::reply(['error' => 'executor_api_disabled'], 404);
        }
        if (!in_array((string) $request->server->get('REMOTE_ADDR', ''), ['127.0.0.1', '::1'], true)) {
            return self::reply(['error' => 'local_access_only'], 403);
        }
        if (!QueueExecutorAccess::authorized($request->headers->get('Authorization'))) {
            return self::reply(['error' => 'unauthorized'], 401);
        }
        try {
            $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
            if (preg_match('~^application/json(?:\s*;|\s*$)~', $contentType) !== 1
                || strlen($request->getContent()) > 2048) {
                throw new \InvalidArgumentException('invalid_ownership_request');
            }
            $decoded = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || array_is_list($decoded)) {
                throw new \InvalidArgumentException('invalid_ownership_object');
            }
            $keys = array_keys($decoded);
            $allowed = ['job_id', 'claim_generation', 'lease_token', 'node', 'pid', 'created_at', 'instance_id'];
            sort($keys);
            sort($allowed);
            if ($keys !== $allowed || !is_int($decoded['job_id']) || !is_int($decoded['claim_generation'])
                || !is_int($decoded['pid']) || !is_string($decoded['lease_token'])
                || !is_string($decoded['node']) || !is_string($decoded['created_at'])
                || !is_string($decoded['instance_id'])) {
                throw new \InvalidArgumentException('invalid_ownership_fields');
            }
        } catch (\InvalidArgumentException|\JsonException) {
            return self::reply(['error' => 'invalid_ownership_envelope'], 422);
        }
        try {
            $registry = new ExecutorOwnershipRegistry(GlobalQueueLocation::path());
            $registered = $registry->register(
                $decoded['job_id'], $decoded['claim_generation'], $decoded['lease_token'],
                $decoded['node'], $decoded['pid'], $decoded['created_at'], $decoded['instance_id'],
            );
            return self::reply([
                'schema' => 'ezs.queue.executor.ownership.v1',
                'job_id' => (int) $registered['id'],
                'claim_generation' => (int) $registered['claim_generation'],
                'registered' => true,
            ]);
        } catch (\DomainException|\InvalidArgumentException) {
            return self::reply(['error' => 'ownership_not_current_or_collision'], 409);
        } catch (\Throwable) {
            return self::reply(['error' => 'ownership_unavailable'], 503);
        }
    }

    private function authorize(Request $request): ?JsonResponse
    {
        // Never touch the canonical database when disabled, on foreign network peers,
        // or when the dedicated executor credential is not provisioned.
        if (!QueueExecutorAccess::enabled()) {
            return self::reply(['error' => 'executor_api_disabled'], 404);
        }
        if (!in_array((string) $request->server->get('REMOTE_ADDR', ''), ['127.0.0.1', '::1'], true)) {
            return self::reply(['error' => 'local_access_only'], 403);
        }
        if (!QueueExecutorAccess::authorized($request->headers->get('Authorization'))) {
            return self::reply(['error' => 'unauthorized'], 401);
        }
        return null;
    }

    private static function body(Request $request): array
    {
        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));
        if (preg_match('~^application/json(?:\s*;|\s*$)~', $contentType) !== 1) {
            throw new \InvalidArgumentException('json_required');
        }
        $raw = $request->getContent();
        if (strlen($raw) > 2048) {
            throw new \InvalidArgumentException('body_too_large');
        }
        $decoded = json_decode($raw, true, 6, JSON_THROW_ON_ERROR);
        if (!is_array($decoded) || array_is_list($decoded)) {
            throw new \InvalidArgumentException('object_required');
        }
        return $decoded;
    }

    private static function attestationSecret(): string
    {
        foreach ([getenv('EZS_QUEUE_LAB_RESULT_ATTESTATION_KEY'),
            $_SERVER['EZS_QUEUE_LAB_RESULT_ATTESTATION_KEY'] ?? null,
            $_ENV['EZS_QUEUE_LAB_RESULT_ATTESTATION_KEY'] ?? null] as $value) {
            if (is_string($value) && $value !== '') {
                return $value;
            }
        }
        return QueueExecutorAccess::localSetting(dirname(__DIR__, 4).'/.env.local', 'EZS_QUEUE_LAB_RESULT_ATTESTATION_KEY');
    }
}
