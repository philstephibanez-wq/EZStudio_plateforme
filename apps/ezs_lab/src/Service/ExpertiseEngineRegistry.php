<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Registre déclaratif des moteurs d'expertise (schéma ezstudio.expertise.engine.v1).
 *
 * Chaque moteur est décrit par un contrat JSON du dépôt (contracts/engines/*.json) :
 * aucune route, endpoint, modèle ou mapping n'est codé en dur côté runtime.
 * Le contrat est validé strictement à la lecture et son empreinte sha256 canonique
 * (champ fingerprint, hors lui-même) est vérifiée, comme pour le sourcing R1I.
 */
final class ExpertiseEngineRegistry
{
    public const SCHEMA_ID = 'ezstudio.expertise.engine.v1';

    private const JSONL_TYPES = ['list', 'duration_seconds', 'meter', 'tempo', 'key', 'plain'];
    private const GRID_IDS = ['1a', '1b', '1c', '2', '3', '4', '5', '5a', '5b', '6', '7', '8', '9'];
    private const ENGINE_ID = '/^[a-z0-9][a-z0-9_-]{0,31}$/';
    private const JOB_KIND = '/^[a-z0-9_]{3,64}$/';
    private const ENV_NAME = '/^[A-Z][A-Z0-9_]{2,63}$/';
    private const MODEL_ID = '/^[a-zA-Z0-9._-]{1,100}$/';

    private const DEFAULT_DIR = __DIR__ . '/../../contracts/engines';

    /** @var array<string, array<string, mixed>>|null */
    private ?array $engines = null;

    public function __construct(
        private readonly string $contractsDir = self::DEFAULT_DIR,
    ) {
    }

    /** @return array<string, array<string, mixed>> moteurs indexés par engine id */
    public function all(): array
    {
        if ($this->engines !== null) {
            return $this->engines;
        }
        $engines = [];
        foreach (glob($this->contractsDir . '/*.json') ?: [] as $file) {
            // Un dossier engines/ peut contenir des contrats d'autres schémas
            // (ex. stems.v1.json) : seuls les contrats d'expertise sont chargés ici.
            $head = json_decode((string) file_get_contents($file), true);
            if (!is_array($head) || ($head['schema'] ?? null) !== self::SCHEMA_ID) {
                continue;
            }
            $engine = $this->load($file);
            $engines[(string) $engine['engine']] = $engine;
        }
        ksort($engines);

        return $this->engines = $engines;
    }

    /** @throws \RuntimeException si le moteur est absent ou son contrat invalide */
    public function get(string $engine): array
    {
        $engines = $this->all();
        if (!isset($engines[$engine])) {
            throw new \RuntimeException('Moteur d’expertise inconnu : ' . $engine);
        }

        return $engines[$engine];
    }

    /** @return array<string, mixed> */
    public function load(string $file): array
    {
        $raw = file_get_contents($file);
        if ($raw === false) {
            throw new \RuntimeException('Contrat illisible : ' . $file);
        }
        try {
            $config = json_decode($raw, true, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new \RuntimeException('Contrat JSON invalide (' . basename($file) . ') : ' . $e->getMessage());
        }
        $errors = self::validate($config);
        if ($errors !== []) {
            throw new \RuntimeException('Contrat invalide (' . basename($file) . ') : ' . implode(' | ', $errors));
        }

        return $config;
    }

    /** @return list<string> liste des erreurs (vide si valide) */
    public static function validate(mixed $config): array
    {
        $errors = [];
        if (!is_array($config) || array_is_list($config) || !isset($config['schema'])) {
            return ['objet JSON requis'];
        }
        if (($config['schema'] ?? null) !== self::SCHEMA_ID) {
            $errors[] = 'schema invalide';
        }
        if (!is_string($config['engine'] ?? null) || preg_match(self::ENGINE_ID, $config['engine']) !== 1) {
            $errors[] = 'engine invalide';
        }
        if (!is_string($config['job_kind'] ?? null) || preg_match(self::JOB_KIND, $config['job_kind']) !== 1) {
            $errors[] = 'job_kind invalide';
        }
        if (!is_string($config['label'] ?? null) || trim($config['label']) === '') {
            $errors[] = 'label requis';
        }

        $controller = $config['controller'] ?? null;
        if (!is_array($controller)
            || !is_string($controller['route'] ?? null) || !str_starts_with($controller['route'], '/')
            || !is_string($controller['route_name'] ?? null) || preg_match('/^[a-z0-9_]+$/', $controller['route_name']) !== 1
            || ($controller['header'] ?? null) !== 'X-EZS-Expertise'
            || !is_string($controller['header_value'] ?? null) || preg_match(self::ENGINE_ID, $controller['header_value']) !== 1) {
            $errors[] = 'controller invalide';
        }

        $api = $config['api'] ?? null;
        if (!is_array($api)
            || !is_string($api['base_url'] ?? null) || !str_starts_with($api['base_url'], 'https://')
            || !is_string($api['key_env'] ?? null) || preg_match(self::ENV_NAME, $api['key_env']) !== 1
            || !is_string($api['default_model'] ?? null) || preg_match(self::MODEL_ID, $api['default_model']) !== 1
            || !is_string($api['model_env'] ?? null) || preg_match(self::ENV_NAME, $api['model_env']) !== 1
            || !is_int($api['timeout_seconds'] ?? null) || $api['timeout_seconds'] < 5 || $api['timeout_seconds'] > 600) {
            $errors[] = 'api invalide';
        }

        $request = $config['request'] ?? null;
        if (!is_array($request)
            || !is_string($request['system_instruction'] ?? null) || trim($request['system_instruction']) === ''
            || !is_string($request['user_template'] ?? null)
            || !str_contains($request['user_template'], '{titre}') || !str_contains($request['user_template'], '{artiste}')) {
            $errors[] = 'request invalide (ancres {titre}/{artiste} requises)';
        }

        $items = $config['grid']['items'] ?? null;
        if (!is_array($items) || count($items) !== count(self::GRID_IDS)) {
            $errors[] = 'grid.items doit contenir exactement ' . count(self::GRID_IDS) . ' items';
        } else {
            $seen = [];
            foreach ($items as $item) {
                $id = is_array($item) ? ($item['id'] ?? null) : null;
                if (!is_string($id) || isset($seen[$id])) {
                    $errors[] = 'grid item id invalide ou doublon';
                    continue;
                }
                $seen[$id] = true;
                if (!in_array($id, self::GRID_IDS, true)) {
                    $errors[] = 'grid item id inconnu : ' . $id;
                }
                if (!is_array($item) || !is_string($item['label'] ?? null) || trim($item['label']) === ''
                    || !in_array($item['jsonl_type'] ?? null, self::JSONL_TYPES, true)) {
                    $errors[] = 'grid item ' . (is_string($id) ? $id : '?') . ' invalide';
                }
            }
            $sorted = array_map('strval', array_keys($seen));
            sort($sorted);
            if ($sorted !== self::GRID_IDS) {
                $errors[] = 'grid.items doit couvrir exactement ' . implode(',', self::GRID_IDS);
            }
        }

        $consumption = $config['consumption'] ?? null;
        if (!is_array($consumption)
            || !is_string($consumption['stats_file'] ?? null) || str_contains($consumption['stats_file'], '..')
            || !is_int($consumption['history_limit'] ?? null) || $consumption['history_limit'] < 1 || $consumption['history_limit'] > 1000) {
            $errors[] = 'consumption invalide';
        }

        $fingerprint = $config['fingerprint'] ?? null;
        if (!is_array($fingerprint)
            || ($fingerprint['algorithm'] ?? null) !== 'sha256-canonical-json'
            || !is_string($fingerprint['sha256'] ?? null)
            || hash_equals($fingerprint['sha256'], self::canonicalSha256($config)) === false) {
            $errors[] = 'fingerprint sha256 invalide';
        }

        return $errors;
    }

    /** Empreinte sha256 du JSON canonique (clés triées, hors champ fingerprint). */
    public static function canonicalSha256(mixed $decoded): string
    {
        return hash('sha256', self::canonicalJsonWithoutFingerprint($decoded));
    }

    private static function canonicalJsonWithoutFingerprint(mixed $v): string
    {
        if (is_array($v)) {
            if (!array_is_list($v)) {
                unset($v['fingerprint']);
                ksort($v);
            }
            return self::canonicalJson($v);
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
