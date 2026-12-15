<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Contrat du moteur STEMS déclaratif (contracts/engines/stems.v1.json,
 * schéma ezstudio.stems.engine.v1). Validé strictement à la lecture et empreinte
 * sha256 canonique vérifiée (même canonicalisation que ExpertiseEngineRegistry,
 * vérifiable aussi côté Python : json.dumps(sort_keys, separators=(',',':'),
 * ensure_ascii=False) hors champ fingerprint).
 */
final class StemsEngineContract
{
    public const SCHEMA_ID = 'ezstudio.stems.engine.v1';

    public function __construct(private readonly string $labRoot)
    {
    }

    public function file(): string
    {
        return $this->labRoot . '/contracts/engines/stems.v1.json';
    }

    /** @return array<string, mixed> contrat validé */
    public function load(): array
    {
        $raw = file_get_contents($this->file());
        if ($raw === false) {
            throw new \RuntimeException('Contrat STEMS illisible : ' . $this->file());
        }
        $config = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        $errors = self::validate($config);
        if ($errors !== []) {
            throw new \RuntimeException('Contrat STEMS invalide : ' . implode(' | ', $errors));
        }

        return $config;
    }

    /** @return list<string> erreurs (vide si valide) */
    public static function validate(mixed $config): array
    {
        $errors = [];
        if (!is_array($config) || array_is_list($config) || ($config['schema'] ?? null) !== self::SCHEMA_ID) {
            return ['schema requis : ' . self::SCHEMA_ID];
        }
        foreach (['engine', 'job_kind', 'output_contract', 'models', 'raw_stems', 'final_stems', 'vocal_split', 'profile_hints'] as $key) {
            if (!isset($config[$key])) {
                $errors[] = 'champ requis manquant : ' . $key;
            }
        }
        if (($config['job_kind'] ?? null) !== 'stems') {
            $errors[] = 'job_kind doit être stems';
        }
        foreach (['instrumental', 'vocal_split'] as $m) {
            if (!is_array($config['models'][$m] ?? null) || !is_string($config['models'][$m]['id'] ?? null) || trim($config['models'][$m]['id']) === '') {
                $errors[] = 'models.' . $m . '.id requis';
            }
        }
        foreach (['raw_stems', 'final_stems'] as $k) {
            if (!is_array($config[$k] ?? null) || $config[$k] === [] || !array_is_list($config[$k])) {
                $errors[] = $k . ' doit être une liste non vide';
            }
        }
        $fp = $config['fingerprint'] ?? null;
        if (!is_array($fp) || ($fp['algorithm'] ?? null) !== 'sha256-canonical-json'
            || !is_string($fp['sha256'] ?? null) || !hash_equals($fp['sha256'], self::canonicalSha256($config))) {
            $errors[] = 'fingerprint sha256 invalide';
        }

        return $errors;
    }

    public static function canonicalSha256(mixed $decoded): string
    {
        return hash('sha256', self::canonicalJsonWithoutFingerprint($decoded));
    }

    private static function canonicalJsonWithoutFingerprint(mixed $v): string
    {
        if (is_array($v) && !array_is_list($v)) {
            unset($v['fingerprint']);
        }

        return self::canonicalJson($v);
    }

    private static function canonicalJson(mixed $v): string
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                return '[' . implode(',', array_map(self::canonicalJson(...), $v)) . ']';
            }
            ksort($v);
            $pairs = [];
            foreach ($v as $k => $x) {
                $pairs[] = json_encode((string) $k, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES) . ':' . self::canonicalJson($x);
            }

            return '{' . implode(',', $pairs) . '}';
        }

        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
