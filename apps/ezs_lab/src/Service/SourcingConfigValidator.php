<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Validation stricte d'une configuration de sourcing R1I (schéma
 * ezstudio.expertise.sourcing.v1). Miroir PHP du schéma JSON : le validateur
 * offline Python (scripts/validate-r1i-sourcing.py) reste la référence schéma ;
 * cette classe applique les mêmes règles côté runtime, sans dépendance externe.
 */
final class SourcingConfigValidator
{
    public const SCHEMA_ID = 'ezstudio.expertise.sourcing.v1';
    public const SCHEMA_ID_V2 = 'ezstudio.expertise.sourcing.v2';
    private const SCHEMA_IDS = [self::SCHEMA_ID, self::SCHEMA_ID_V2];

    public const REJECTION_REASONS = [
        'blacklist_exclude',
        'blacklist_penalty_below_threshold',
        'duplicate_url',
        'syndication_duplicate',
        'off_topic',
        'over_budget',
        'invalid_source_structure',
        'not_in_corpus',
        'low_score',
    ];

    private const ITEM_ID = '/^(0|[1-9][a-c]?)$/';
    private const DOMAIN = '/^(?=.{1,253}\\.?$)([a-z0-9]([a-z0-9-]{0,61}[a-z0-9])?\\.)+[a-z]{2,63}\\.?$/';
    private const QUERY_TEMPLATE = '/^(?:[^{}]|\{titre\}|\{artiste\})*$/';
    private const PROVIDER = '/^[a-z0-9][a-z0-9._-]{0,63}$/';
    private const SEMVER = '/^\d+\.\d+\.\d+$/';

    /**
     * Empreinte sha256 du JSON canonique, identique au validateur Python
     * (json.dumps sort_keys=True, separators=(",",":"), ensure_ascii=False) :
     * clés d'objets triées par strcmp, sans le champ fingerprint.
     */
    public static function canonicalSha256(mixed $decoded): string
    {
        $body = $decoded;
        if (is_array($body)) {
            unset($body['fingerprint']);
        } elseif (is_object($body)) {
            $body = clone $body;
            unset($body->fingerprint);
        }

        return hash('sha256', self::canonicalJson($body));
    }

    private static function canonicalJson(mixed $v): string
    {
        if (is_array($v)) {
            if (array_is_list($v)) {
                return '[' . implode(',', array_map(self::canonicalJson(...), $v)) . ']';
            }
            $entries = [];
            foreach ($v as $k => $val) {
                $entries[] = [(string) $k, $val];
            }
            usort($entries, fn (array $a, array $b) => strcmp($a[0], $b[0]));
            $parts = [];
            foreach ($entries as [$k, $val]) {
                $parts[] = self::jsonScalar($k) . ':' . self::canonicalJson($val);
            }

            return '{' . implode(',', $parts) . '}';
        }

        return self::jsonScalar($v);
    }

    private static function jsonScalar(mixed $v): string
    {
        return (string) json_encode($v, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR);
    }

    /** @return list<string> liste des erreurs (vide si la config est valide) */
    public static function validate(array $c): array
    {
        $errors = [];
        $err = function (string $path, string $msg) use (&$errors): void {
            $errors[] = $path . ': ' . $msg;
        };

        $rootKeys = ['schema', 'config_version', 'fingerprint', 'web_search', 'source_policy', 'ranking', 'corpus', 'rejection_reasons',
            'structured_probes', 'inference'];
        foreach (array_keys($c) as $k) {
            if (!in_array($k, $rootKeys, true)) {
                $err((string) $k, 'clé inconnue (additionalProperties interdit)');
            }
        }
        foreach (['schema', 'config_version', 'fingerprint', 'web_search', 'source_policy', 'ranking', 'corpus', 'rejection_reasons'] as $k) {
            if (!array_key_exists($k, $c)) {
                $err($k, 'clé requise manquante');
            }
        }
        if (isset($c['schema']) && !in_array($c['schema'], self::SCHEMA_IDS, true)) {
            $err('schema', 'const attendue ' . implode(' ou ', self::SCHEMA_IDS));
        }
        if (isset($c['config_version']) && (!is_string($c['config_version']) || !preg_match(self::SEMVER, $c['config_version']))) {
            $err('config_version', 'version semver requise (ex. 1.0.0)');
        }

        // fingerprint
        $fp = $c['fingerprint'] ?? null;
        if (!is_array($fp) || ($fp['algorithm'] ?? null) !== 'sha256-canonical-json'
            || !is_string($fp['sha256'] ?? null) || !preg_match('/^[a-f0-9]{64}$/', $fp['sha256'])) {
            $err('fingerprint', 'algorithm=sha256-canonical-json + sha256 hex 64 requis');
        } elseif (self::isStructurallyComplete($c)) {
            $expected = self::canonicalSha256($c);
            if ($fp['sha256'] !== $expected) {
                $err('fingerprint.sha256', "empreinte attendue $expected, trouvée {$fp['sha256']}");
            }
        }

        // web_search
        $ws = $c['web_search'] ?? null;
        if (is_array($ws)) {
            $wsKeys = ['enabled', 'provider', 'https_only', 'timeout_seconds', 'max_results_per_query', 'max_candidates_per_item', 'queries'];
            foreach (array_keys($ws) as $k) {
                if (!in_array($k, $wsKeys, true)) {
                    $err("web_search.$k", 'clé inconnue');
                }
            }
            foreach ($wsKeys as $k) {
                if (!array_key_exists($k, $ws)) {
                    $err("web_search.$k", 'clé requise manquante');
                }
            }
            if (isset($ws['enabled']) && !is_bool($ws['enabled'])) {
                $err('web_search.enabled', 'booléen requis');
            }
            if (isset($ws['https_only']) && !is_bool($ws['https_only'])) {
                $err('web_search.https_only', 'booléen requis');
            }
            if (isset($ws['provider']) && (!is_string($ws['provider']) || !preg_match(self::PROVIDER, $ws['provider']))) {
                $err('web_search.provider', 'nom de fournisseur invalide');
            }
            if (isset($ws['timeout_seconds']) && (!is_numeric($ws['timeout_seconds']) || $ws['timeout_seconds'] < 1 || $ws['timeout_seconds'] > 120)) {
                $err('web_search.timeout_seconds', 'requis entre 1 et 120');
            }
            if (isset($ws['max_results_per_query']) && (!is_int($ws['max_results_per_query']) || $ws['max_results_per_query'] < 1 || $ws['max_results_per_query'] > 50)) {
                $err('web_search.max_results_per_query', 'entier 1..50 requis');
            }
            if (isset($ws['max_candidates_per_item']) && (!is_int($ws['max_candidates_per_item']) || $ws['max_candidates_per_item'] < 1 || $ws['max_candidates_per_item'] > 200)) {
                $err('web_search.max_candidates_per_item', 'entier 1..200 requis');
            }
            $q = $ws['queries'] ?? null;
            if (!is_array($q) || $q === [] || count($q) > 32) {
                $err('web_search.queries', 'objet non vide (max 32 items) requis');
            } elseif (is_array($q)) {
                foreach ($q as $item => $list) {
                    $item = (string) $item; // json_decode convertit les clés numériques en int
                    if (!preg_match(self::ITEM_ID, $item)) {
                        $err('web_search.queries', "clé d'item invalide : $item");
                    }
                    if (!is_array($list) || count($list) < 1 || count($list) > 12) {
                        $err("web_search.queries.$item", 'liste de 1 à 12 requêtes requise');
                        continue;
                    }
                    foreach ($list as $i => $tpl) {
                        if (!is_string($tpl) || $tpl === '' || strlen($tpl) > 300 || !preg_match(self::QUERY_TEMPLATE, $tpl)) {
                            $err("web_search.queries.$item.$i", 'requête invalide (placeholders autorisés : {titre}, {artiste})');
                        }
                    }
                }
            }
        } elseif (array_key_exists('web_search', $c)) {
            $err('web_search', 'objet requis');
        }

        // source_policy
        $sp = $c['source_policy'] ?? null;
        if (is_array($sp)) {
            foreach (array_keys($sp) as $k) {
                if (!in_array($k, ['default_state', 'whitelist', 'blacklist'], true)) {
                    $err("source_policy.$k", 'clé inconnue');
                }
            }
            if (($sp['default_state'] ?? null) !== 'neutral') {
                $err('source_policy.default_state', "const 'neutral' requise");
            }
            foreach (['whitelist', 'blacklist'] as $listName) {
                $list = $sp[$listName] ?? null;
                if (!is_array($list) || count($list) > 200) {
                    $err("source_policy.$listName", 'liste (max 200) requise');
                    continue;
                }
                foreach ($list as $i => $rule) {
                    $errors = array_merge($errors, self::validateDomainRule($rule, "source_policy.$listName.$i", $listName === 'blacklist'));
                }
            }
        } elseif (array_key_exists('source_policy', $c)) {
            $err('source_policy', 'objet requis');
        }

        // ranking
        $rk = $c['ranking'] ?? null;
        if (is_array($rk)) {
            foreach (array_keys($rk) as $k) {
                if (!in_array($k, ['weights', 'whitelist_bonus_max', 'min_score'], true)) {
                    $err("ranking.$k", 'clé inconnue');
                }
            }
            $weights = $rk['weights'] ?? null;
            $weightKeys = ['relevance', 'authority', 'recording_match', 'evidence_quality', 'freshness'];
            if (!is_array($weights)) {
                $err('ranking.weights', 'objet requis');
            } else {
                foreach (array_keys($weights) as $k) {
                    if (!in_array($k, $weightKeys, true)) {
                        $err("ranking.weights.$k", 'critère inconnu');
                    }
                }
                foreach ($weightKeys as $k) {
                    if (!array_key_exists($k, $weights)) {
                        $err("ranking.weights.$k", 'poids requis manquant');
                    } elseif (!is_numeric($weights[$k]) || $weights[$k] < 0 || $weights[$k] > 1000) {
                        $err("ranking.weights.$k", 'poids numérique 0..1000 requis');
                    }
                }
            }
            if (isset($rk['whitelist_bonus_max']) && (!is_numeric($rk['whitelist_bonus_max']) || $rk['whitelist_bonus_max'] < 0 || $rk['whitelist_bonus_max'] > 100)) {
                $err('ranking.whitelist_bonus_max', 'nombre 0..100 requis');
            }
            if (isset($rk['min_score']) && (!is_numeric($rk['min_score']) || $rk['min_score'] < 0)) {
                $err('ranking.min_score', 'nombre >= 0 requis');
            }
        } elseif (array_key_exists('ranking', $c)) {
            $err('ranking', 'objet requis');
        }

        // corpus
        $co = $c['corpus'] ?? null;
        if (is_array($co)) {
            foreach (array_keys($co) as $k) {
                if (!in_array($k, ['max_sources_per_item', 'keep_rejected_candidates', 'detect_syndication', 'dedupe'], true)) {
                    $err("corpus.$k", 'clé inconnue');
                }
            }
            if (isset($co['max_sources_per_item']) && (!is_int($co['max_sources_per_item']) || $co['max_sources_per_item'] < 1 || $co['max_sources_per_item'] > 50)) {
                $err('corpus.max_sources_per_item', 'entier 1..50 requis');
            }
            foreach (['keep_rejected_candidates', 'detect_syndication'] as $k) {
                if (isset($co[$k]) && !is_bool($co[$k])) {
                    $err("corpus.$k", 'booléen requis');
                }
            }
            $dedupe = $co['dedupe'] ?? null;
            if (!is_array($dedupe) || count($dedupe) !== 1 || ($dedupe['normalize'] ?? null) !== 'lowercase-strip-www-strip-trailing-slash') {
                $err('corpus.dedupe', "normalize=lowercase-strip-www-strip-trailing-slash requis");
            }
        } elseif (array_key_exists('corpus', $c)) {
            $err('corpus', 'objet requis');
        }

        // rejection_reasons
        $rr = $c['rejection_reasons'] ?? null;
        if (!is_array($rr) || $rr === [] || count($rr) !== count(array_unique($rr))
            || array_diff($rr, self::REJECTION_REASONS) !== []) {
            $err('rejection_reasons', 'liste non vide et unique de motifs normalisés requis');
        }

        // structured_probes (v2, optionnel)
        if (array_key_exists('structured_probes', $c)) {
            $probes = $c['structured_probes'];
            if (!is_array($probes) || count($probes) > 20) {
                $err('structured_probes', 'liste (max 20) requise');
            } elseif (is_array($probes)) {
                foreach ($probes as $i => $probe) {
                    $path = "structured_probes.$i";
                    if (!is_array($probe)) { $err($path, 'objet requis'); continue; }
                    foreach (array_keys($probe) as $k) {
                        if (!in_array($k, ['id', 'provider', 'enabled', 'items', 'url_template', 'response', 'extract'], true)) {
                            $err("$path.$k", 'clé inconnue');
                        }
                    }
                    foreach (['id', 'provider', 'enabled', 'items', 'url_template', 'response'] as $k) {
                        if (!array_key_exists($k, $probe)) { $err("$path.$k", 'clé requise manquante'); }
                    }
                    if (isset($probe['extract'])) {
                        $ex = $probe['extract'];
                        if (!is_array($ex) || count($ex) > 12) { $err("$path.extract", 'objet item->{path,type} requis (max 12)'); }
                        else {
                            foreach ($ex as $itemId => $spec) {
                                $itemId = (string) $itemId; // json_decode: clés numériques -> int
                                if (!preg_match(self::ITEM_ID, $itemId)) { $err("$path.extract.$itemId", 'item_id invalide'); continue; }
                                if (!is_array($spec) || !isset($spec['path'], $spec['type'])
                                    || !is_string($spec['path']) || $spec['path'] === '' || strlen($spec['path']) > 200
                                    || !in_array($spec['type'], ['int', 'float', 'str'], true)) {
                                    $err("$path.extract.$itemId", '{path (1..200), type int|float|str} requis');
                                }
                            }
                        }
                    }
                    if (isset($probe['url_template']) && (!is_string($probe['url_template'])
                        || !preg_match('/^https:\/\/(?:[^{}]|\{titre\}|\{artiste\})+$/', $probe['url_template']))) {
                        $err("$path.url_template", 'URL https avec {titre}/{artiste} uniquement');
                    }
                    if (isset($probe['response']) && (!is_array($probe['response'])
                        || !isset($probe['response']['list_path'], $probe['response']['fields'])
                        || !is_array($probe['response']['fields'])
                        || array_diff(['url', 'title', 'snippet'], array_keys($probe['response']['fields'])) !== [])) {
                        $err("$path.response", 'list_path + fields{url,title,snippet} requis');
                    }
                    if (isset($probe['items']) && $probe['items'] !== '*'
                        && (!is_array($probe['items']) || array_filter($probe['items'], fn ($x) => !is_string($x) || !preg_match(self::ITEM_ID, $x)) !== [])) {
                        $err("$path.items", "'*' ou liste d'items valides requise");
                    }
                }
            }
        }

        // inference (v2, optionnel)
        if (array_key_exists('inference', $c)) {
            $inf = $c['inference'];
            if (!is_array($inf) || count($inf) !== 2 || !isset($inf['max_tokens'], $inf['verify_pass'])
                || !is_int($inf['max_tokens']) || $inf['max_tokens'] < 1024 || $inf['max_tokens'] > 32768
                || !is_bool($inf['verify_pass'])) {
                $err('inference', 'max_tokens (1024..32768) + verify_pass (booléen) requis');
            }
        }

        return $errors;
    }

    /** @return list<string> */
    private static function validateDomainRule(mixed $rule, string $path, bool $isBlacklist): array
    {
        $errors = [];
        if (!is_array($rule)) {
            return [$path . ': objet requis'];
        }
        $allowed = $isBlacklist
            ? ['domain', 'match', 'mode', 'penalty', 'items']
            : ['domain', 'match', 'bonus', 'items'];
        foreach (array_keys($rule) as $k) {
            if (!in_array($k, $allowed, true)) {
                $errors[] = "$path.$k: clé inconnue";
            }
        }
        $required = $isBlacklist ? ['domain', 'match', 'mode', 'items'] : ['domain', 'match', 'bonus', 'items'];
        foreach ($required as $k) {
            if (!array_key_exists($k, $rule)) {
                $errors[] = "$path.$k: clé requise manquante";
            }
        }
        if (isset($rule['domain']) && (!is_string($rule['domain']) || !preg_match(self::DOMAIN, $rule['domain']))) {
            $errors[] = "$path.domain: domaine invalide (minuscules, sans protocole ni chemin)";
        }
        if (isset($rule['match']) && !in_array($rule['match'], ['exact', 'subdomains'], true)) {
            $errors[] = "$path.match: 'exact' ou 'subdomains' uniquement (jamais de sous-chaîne)";
        }
        if ($isBlacklist) {
            if (isset($rule['mode']) && !in_array($rule['mode'], ['exclude', 'penalize'], true)) {
                $errors[] = "$path.mode: 'exclude' ou 'penalize' uniquement";
            }
            if (($rule['mode'] ?? null) === 'penalize' && (!isset($rule['penalty']) || !is_numeric($rule['penalty']) || $rule['penalty'] < 0 || $rule['penalty'] > 1000)) {
                $errors[] = "$path.penalty: requis (0..1000) quand mode=penalize";
            }
        } elseif (isset($rule['bonus']) && (!is_numeric($rule['bonus']) || $rule['bonus'] < 0 || $rule['bonus'] > 100)) {
            $errors[] = "$path.bonus: nombre 0..100 requis";
        }
        if (isset($rule['items'])) {
            $items = $rule['items'];
            if ($items === '*') {
                // portée globale
            } elseif (is_array($items) && $items !== [] && count($items) <= 16 && count($items) === count(array_unique(array_map('strval', $items)))
                && array_filter($items, fn ($i) => !preg_match(self::ITEM_ID, (string) $i)) === []) {
                // portée par item
            } else {
                $errors[] = "$path.items: '*' ou liste d'items valides requise";
            }
        }

        return $errors;
    }

    /** Vrai si toutes les sections requises sont présentes (pour vérifier l'empreinte seulement sur une config complète). */
    private static function isStructurallyComplete(array $c): bool
    {
        foreach (['schema', 'config_version', 'web_search', 'source_policy', 'ranking', 'corpus', 'rejection_reasons'] as $k) {
            if (!array_key_exists($k, $c)) {
                return false;
            }
        }

        return true;
    }
}
