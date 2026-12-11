<?php

declare(strict_types=1);

namespace Shared\Quota;

use Symfony\Component\HttpFoundation\{Request, JsonResponse};
use Symfony\Component\Routing\Attribute\Route;

/**
 * Suivi de la consommation du moteur d'expertise Gemini (compteur local du lab,
 * alimenté par les usageMetadata de l'API — l'ancienne sonde Codex/ChatGPT est
 * supprimée) + registre des tentatives (AttemptLedger) pour la télémétrie FIFO.
 */
final class QuotaController
{
    public function __construct(private readonly string $root, private readonly string $environment) {}

    private function local(Request $r): bool
    {
        return in_array($r->getClientIp(), ['127.0.0.1', '::1'], true)
            && in_array($r->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true);
    }

    private function answer(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/gemini/quota/status', name: 'ezs_quota_status', methods: ['GET'])]
    public function status(Request $r): JsonResponse
    {
        if (!$this->local($r)) {
            return $this->answer(['error' => 'local_only'], 403);
        }
        require_once __DIR__ . '/AttemptLedger.php';
        require_once __DIR__ . '/GeminiConsumptionProvider.php';
        try {
            $rows = AttemptLedger::rows($this->root, $this->environment === 'test');
            return $this->answer([
                'consumption' => GeminiConsumptionProvider::read($this->root),
                'active' => array_values(array_map(
                    static fn ($v) => array_intersect_key($v, array_flip(['job', 'song', 'run', 'revision', 'stage', 'stage_at', 'started_at'])),
                    array_filter($rows ?? [], static fn ($v) => ($v['status'] ?? null) === 'open')
                )),
                'statistics' => AttemptLedger::stats($rows),
            ]);
        } catch (\Throwable) {
            return $this->answer(['error' => 'unavailable'], 503);
        }
    }
}
