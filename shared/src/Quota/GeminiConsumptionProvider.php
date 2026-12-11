<?php

declare(strict_types=1);

namespace Shared\Quota;

/**
 * Relevé de consommation du moteur d'expertise Gemini (remplace l'ancienne
 * sonde Codex/ChatGPT). Source : compteur local du lab
 * (apps/ezs_lab/var/gemini/stats.json, alimenté par GeminiExpertiseClient
 * depuis les usageMetadata de l'API). Lecture seule, jamais d'appel réseau.
 */
final class GeminiConsumptionProvider
{
    private const EMPTY = [
        'totals' => ['api_calls' => 0, 'cache_hits' => 0, 'prompt_tokens' => 0, 'candidates_tokens' => 0, 'thoughts_tokens' => 0, 'total_tokens' => 0],
        'by_model' => [],
        'history' => [],
    ];

    /** @return array{totals: array<string, int>, by_model: array<string, array<string, int>>, history: list<array<string, mixed>>} */
    public static function read(string $root, int $historyLimit = 25): array
    {
        $file = $root . '/apps/ezs_lab/var/gemini/stats.json';
        if (!is_file($file)) {
            return self::EMPTY;
        }
        $raw = json_decode((string) file_get_contents($file), true);
        if (!is_array($raw) || !isset($raw['totals']) || !is_array($raw['totals'])) {
            return self::EMPTY;
        }

        return [
            'totals' => array_merge(self::EMPTY['totals'], $raw['totals']),
            'by_model' => is_array($raw['by_model'] ?? null) ? $raw['by_model'] : [],
            'history' => array_slice(is_array($raw['history'] ?? null) ? array_values($raw['history']) : [], 0, $historyLimit),
        ];
    }
}
