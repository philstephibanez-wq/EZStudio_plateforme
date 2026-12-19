<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Client du moteur d'expertise déclaratif « gemini » (contrat
 * contracts/engines/gemini.v1.json, schéma ezstudio.expertise.engine.v1).
 *
 * - Appelle l'API Gemini (generateContent + Google Search Grounding) avec la clé
 *   d'environnement déclarée dans le contrat (GEMINI_API_KEY).
 * - Normalise la grille 1a..9 puis la convertit en JSONL item-par-ligne compatible
 *   validate_expertise.py, en suivant le mapping jsonl_type déclaré dans le contrat.
 * - Enregistre la consommation (usageMetadata) dans le fichier stats déclaré.
 *
 * Les méthodes normalizeGrid()/gridToJsonl() sont pures : testables hors ligne.
 */
final class GeminiExpertiseClient
{
    private const GRID_KEYS = ['1a', '1b', '1c', '2', '3', '4', '5', '5a', '5b', '6', '7', '8', '9'];

    public function __construct(
        private readonly ExpertiseEngineRegistry $registry,
        private readonly string $labRoot,
    ) {
    }

    /** @return array<string, mixed> contrat du moteur gemini */
    public function contract(): array
    {
        return $this->registry->get('gemini');
    }

    /** Lit une variable d'environnement : $_ENV (Dotenv) puis getenv (process). */
    private static function env(string $name): string
    {
        $v = $_ENV[$name] ?? $_SERVER[$name] ?? getenv($name);

        return is_string($v) ? $v : '';
    }

    public function defaultModel(): string
    {
        $api = $this->contract()['api'];
        $env = self::env($api['model_env']);

        return $env !== '' ? $env : (string) $api['default_model'];
    }

    public function apiKey(): string
    {
        return self::env($this->contract()['api']['key_env']);
    }

    /**
     * Appelle l'API Gemini et retourne le bundle normalisé.
     *
     * @return array{
     *   items: array<string, array{valeur: mixed, detail: string, urls: list<string>, refs: array<int, array{label: string, url: string}>}>,
     *   sources: array<int, array{title: string, label: string, url: string}>,
     *   usage: array{prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int},
     *   model: string
     * }
     */
    public function document(string $titre, string $interprete, string $duree = '', ?string $model = null, ?string $systemInstruction = null, ?string $audioSha = null, ?string $audioFingerprint = null): array
    {
        $contract = $this->contract();
        $api = $contract['api'];
        $apiKey = $this->apiKey();
        if ($apiKey === '') {
            throw new \RuntimeException('Clé API Gemini manquante (' . $api['key_env'] . ').');
        }
        $model = $model !== null && $model !== '' ? $model : $this->defaultModel();

        $request = $contract['request'];
        $user = strtr((string) $request['user_template'], [
            '{titre}' => $titre,
            '{artiste}' => $interprete,
            '{duree}' => $duree !== '' ? $duree : 'Non fournie',
            // Ancre catalogue (moteur gemini_sf) : version exacte de l'enregistrement.
            '{audio_sha256}' => $audioSha ?? '',
            '{audio_fingerprint}' => $audioFingerprint !== null && $audioFingerprint !== '' ? mb_substr($audioFingerprint, 0, 64) . '…' : '',
        ]);

        // Les objets vides du contrat (ex. {"googleSearch": {}}) sont décodés en [] par
        // json_decode(assoc) ; il faut les réécrire en stdClass pour que le JSON envoyé
        // contienne bien {} et pas [] ("cannot start list" sinon).
        $tools = array_map(
            static fn (array $tool): array => array_map(
                static fn (mixed $v): mixed => is_array($v) && $v === [] ? new \stdClass() : $v,
                $tool
            ),
            is_array($request['tools'] ?? null) ? $request['tools'] : []
        );

        $payload = [
            'systemInstruction' => ['parts' => [['text' => $systemInstruction ?? (string) $request['system_instruction']]]],
            'contents' => [['role' => 'user', 'parts' => [['text' => $user]]]],
            'tools' => $tools,
            'generationConfig' => [
                'temperature' => $request['generation_config']['temperature'],
                'responseMimeType' => $request['generation_config']['response_mime_type'],
            ],
        ];

        $url = rtrim((string) $api['base_url'], '/') . '/models/' . rawurlencode($model) . ':generateContent';
        $ch = curl_init($url);
        if ($ch === false) {
            throw new \RuntimeException('Impossible d’initialiser cURL.');
        }
        curl_setopt_array($ch, [
            CURLOPT_POST => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HTTPHEADER => [
                'Content-Type: application/json',
                'x-goog-api-key: ' . $apiKey,
            ],
            CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            CURLOPT_TIMEOUT => (int) $api['timeout_seconds'],
        ]);
        $raw = curl_exec($ch);
        $errNo = curl_errno($ch);
        $err = curl_error($ch);
        $http = (int) curl_getinfo($ch, CURLINFO_HTTP_CODE);
        curl_close($ch);
        if ($errNo !== 0) {
            throw new \RuntimeException("Erreur cURL ($errNo) : $err");
        }
        $decoded = json_decode((string) $raw, true);
        if ($http < 200 || $http >= 300) {
            $msg = is_array($decoded) ? (string) ($decoded['error']['message'] ?? $raw) : (string) $raw;
            throw new \RuntimeException("Erreur API Gemini (HTTP $http) : $msg");
        }
        if (!is_array($decoded)) {
            throw new \RuntimeException('Réponse Gemini illisible.');
        }

        $parts = $decoded['candidates'][0]['content']['parts'] ?? [];
        $jsonText = null;
        foreach ($parts as $part) {
            if (isset($part['text']) && is_string($part['text']) && trim($part['text']) !== '') {
                $jsonText = $part['text'];
                break;
            }
        }
        if ($jsonText === null) {
            throw new \RuntimeException('Réponse Gemini inattendue : contenu texte absent.');
        }
        $clean = preg_replace('/^```(?:json)?\s*|\s*```$/i', '', trim($jsonText)) ?? trim($jsonText);
        $fiche = json_decode($clean, true);
        if (!is_array($fiche)) {
            throw new \RuntimeException('Le texte retourné n’est pas un JSON valide.');
        }

        $items = $this->normalizeGrid($fiche);
        $sources = $this->extractGroundingSources($decoded);
        $items = $this->attachGroundingRefs($decoded, $items);

        $um = is_array($decoded['usageMetadata'] ?? null) ? $decoded['usageMetadata'] : [];
        $p = (int) ($um['promptTokenCount'] ?? 0);
        $c = (int) ($um['candidatesTokenCount'] ?? 0);
        $t = (int) ($um['thoughtsTokenCount'] ?? 0);

        return [
            'items' => $items,
            'sources' => $sources,
            'usage' => [
                'prompt_tokens' => $p,
                'candidates_tokens' => $c,
                'thoughts_tokens' => $t,
                'total_tokens' => (int) ($um['totalTokenCount'] ?? ($p + $c + $t)),
            ],
            'model' => $model,
        ];
    }

    /**
     * Contrat de sources (whitelist/blacklist de domaines) — moteur gemini_sf.
     * @return array{whitelist: list<array{domain: string, match: string}>, blacklist: list<array{domain: string, match: string, mode?: string, penalty?: int}>}
     */
    private function sourcesContract(): array
    {
        $rel = (string) ($this->contract()['request']['sources_contract'] ?? 'contracts/PROFILE_SOURCES.json');
        $path = $this->labRoot . '/' . $rel;
        if (!is_file($path)) {
            return ['whitelist' => [], 'blacklist' => []];
        }
        $d = json_decode((string) file_get_contents($path), true);
        if (!is_array($d)) {
            return ['whitelist' => [], 'blacklist' => []];
        }
        return [
            'whitelist' => is_array($d['whitelist'] ?? null) ? $d['whitelist'] : [],
            'blacklist' => is_array($d['blacklist'] ?? null) ? $d['blacklist'] : [],
        ];
    }

    /** Hôte effectif d'une URL : résout les redirects vertexaisearch (HEAD + cache 24 h). */
    private function effectiveHost(string $url): ?string
    {
        $host = parse_url($url, PHP_URL_HOST);
        if (!is_string($host) || $host === '') {
            return null;
        }
        $host = strtolower($host);
        if (!str_contains($host, 'vertexaisearch.cloud.google.com')) {
            return $host;
        }
        $cacheDir = $this->labRoot . '/var/cache/ezs_lab/redirect_hosts';
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0775, true);
        }
        $key = hash('sha256', $url);
        $cacheFile = $cacheDir . '/' . $key . '.txt';
        if (is_file($cacheFile) && (time() - (int) @filemtime($cacheFile)) < 86400) {
            $cached = trim((string) @file_get_contents($cacheFile));
            return $cached !== '' ? $cached : null;
        }
        $ch = curl_init($url);
        if ($ch === false) {
            return $host;
        }
        curl_setopt_array($ch, [
            CURLOPT_NOBODY => true,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_FOLLOWLOCATION => false,
            CURLOPT_TIMEOUT => 8,
            CURLOPT_HEADER => true,
            CURLOPT_SSL_VERIFYPEER => true,
        ]);
        $head = curl_exec($ch);
        $errNo = curl_errno($ch);
        curl_close($ch);
        $resolved = $host;
        if ($errNo === 0 && is_string($head) && preg_match('#^Location:\s*(\S+)#mi', $head, $m)) {
            $target = parse_url(trim($m[1]), PHP_URL_HOST);
            if (is_string($target) && $target !== '') {
                $resolved = strtolower($target);
            }
        }
        @file_put_contents($cacheFile, $resolved);
        return $resolved;
    }

    /** Un domaine matche-t-il une règle (exact / subdomains) ? */
    private static function domainMatches(string $host, string $domain, string $match): bool
    {
        $domain = strtolower($domain);
        if ($match === 'subdomains') {
            return $host === $domain || str_ends_with($host, '.' . $domain);
        }
        return $host === $domain;
    }

    /** Filtre une URL de source selon le contrat de sources (whitelist/blacklist). */
    private function sourceAllowed(string $url): bool
    {
        if (!$this->isHttpsUrl($url)) {
            return false;
        }
        $host = $this->effectiveHost($url);
        if ($host === null) {
            return false;
        }
        $c = $this->sourcesContract();
        foreach ($c['blacklist'] as $rule) {
            if (($rule['mode'] ?? 'exclude') === 'exclude'
                && self::domainMatches($host, (string) $rule['domain'], (string) ($rule['match'] ?? 'exact'))) {
                return false;
            }
        }
        $wl = $c['whitelist'];
        if ($wl === []) {
            return true;
        }
        foreach ($wl as $rule) {
            if (self::domainMatches($host, (string) $rule['domain'], (string) ($rule['match'] ?? 'exact'))) {
                return true;
            }
        }
        return false;
    }

    /**
     * Normalise la grille brute retournée par le modèle en items 1a..9 (+5a/5b).
     * AUCUN CAST : « valeur » est conservée telle quelle (type natif JSON du modèle,
     * y compris null) ; aucun statut documentaire n'est produit ni conservé.
     * Seules les URLs sont filtrées (validation de format, pas de coercition).
     * Pur : aucun accès réseau ni disque.
     *
     * @param array<string, mixed> $fiche
     * @return array<string, array{valeur: mixed, detail: string, urls: list<string>}>
     */
    public function normalizeGrid(array $fiche): array
    {
        $items = [];
        foreach (self::GRID_KEYS as $key) {
            $item = $fiche[$key] ?? null;
            $urls = [];
            if (is_array($item) && isset($item['urls']) && is_array($item['urls'])) {
                foreach ($item['urls'] as $u) {
                    if (is_string($u) && $this->sourceAllowed($u)) {
                        $urls[] = $u;
                    }
                }
            }
            $items[$key] = [
                'valeur' => is_array($item) && array_key_exists('valeur', $item) ? $item['valeur'] : null,
                'detail' => is_array($item) && isset($item['detail']) && is_string($item['detail']) ? $item['detail'] : '',
                'urls' => array_values(array_unique($urls)),
            ];
        }

        return $items;
    }

    /**
     * Convertit la grille normalisée en JSONL item-par-ligne (items « 1 » + 1a..9).
     * AUCUN CAST ni fallback : la valeur du modèle est émise telle quelle dans la
     * ligne JSONL ; c'est le validateur (validate_expertise.py) qui juge sa conformité
     * aux types déclarés dans le contrat. Le commentaire ne contient que le « detail ».
     * Pur : testable hors ligne.
     *
     * @param array<string, array{valeur: mixed, detail: string, refs?: list<array{label: string, url: string}>, urls?: list<string>}> $items
     * @param array{titre: string, interprete: string, duree?: string} $identity
     */
    public function gridToJsonl(array $items, array $identity): string
    {
        $globalUrls = [];
        foreach ($items as $item) {
            foreach (($item['refs'] ?? $item['urls'] ?? []) as $ref) {
                $url = is_array($ref) ? (string) ($ref['url'] ?? '') : (string) $ref;
                if ($this->sourceAllowed($url)) {
                    $globalUrls[$url] = true;
                }
            }
        }

        $lines = [];
        // Item 1 : identification de la chanson (sources = sources globales grounding).
        $identitySources = array_keys($globalUrls);
        $lines[] = $this->jsonlLine('1', [
            'titre' => $identity['titre'],
            'interprete' => $identity['interprete'],
            'duree' => $identity['duree'] ?? null,
        ], $identitySources, 'Identification de la version expertisée.');

        foreach (self::GRID_KEYS as $key) {
            $item = $items[$key] ?? ['valeur' => null, 'detail' => '', 'urls' => []];
            $urls = [];
            foreach (($item['refs'] ?? $item['urls'] ?? []) as $ref) {
                $url = is_array($ref) ? (string) ($ref['url'] ?? '') : (string) $ref;
                if ($this->sourceAllowed($url)) {
                    $urls[$url] = true;
                }
            }
            $lines[] = $this->jsonlLine($key, $item['valeur'] ?? null, array_keys($urls), (string) ($item['detail'] ?? ''));
        }

        return implode("\n", $lines) . "\n";
    }

    private function jsonlLine(string $itemId, mixed $valeur, array $sources, string $commentaire): string
    {
        return (string) json_encode([
            'item_id' => $itemId,
            'valeur' => $valeur,
            'sources' => array_values($sources),
            'commentaire' => $commentaire,
        ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }

    private function isHttpsUrl(string $url): bool
    {
        if (!str_starts_with($url, 'https://') || preg_match('/[\s\\<>"]/', $url)) {
            return false;
        }
        $host = parse_url($url, PHP_URL_HOST);

        return is_string($host) && $host !== '';
    }

    /** @return array<int, array{title: string, label: string, url: string}> */
    private function extractGroundingSources(array $decoded): array
    {
        $meta = $decoded['candidates'][0]['groundingMetadata'] ?? [];
        $sources = [];
        $seen = [];
        foreach (($meta['groundingChunks'] ?? []) as $chunk) {
            $uri = trim((string) ($chunk['web']['uri'] ?? ''));
            $title = trim((string) ($chunk['web']['title'] ?? ''));
            if (!$this->sourceAllowed($uri) || isset($seen[$uri])) {
                continue;
            }
            $seen[$uri] = true;
            $sources[] = ['title' => $title !== '' ? $title : $this->linkLabel($uri), 'label' => $this->linkLabel($uri, $title), 'url' => $uri];
        }

        return $sources;
    }

    /**
     * Associe les chunks grounding aux items via groundingSupports (segments « "1a": ... »).
     *
     * @param array<string, array{valeur: mixed, detail: string, urls: list<string>}> $items
     * @return array<string, array{statut: string, valeur: string, detail: string, urls: list<string>, refs: list<array{label: string, url: string}>>>
     */
    private function attachGroundingRefs(array $decoded, array $items): array
    {
        $meta = $decoded['candidates'][0]['groundingMetadata'] ?? [];
        $chunks = $meta['groundingChunks'] ?? [];
        $indexed = [];
        foreach ($chunks as $idx => $chunk) {
            $uri = trim((string) ($chunk['web']['uri'] ?? ''));
            if ($this->sourceAllowed($uri)) {
                $indexed[(int) $idx] = ['label' => $this->linkLabel($uri, (string) ($chunk['web']['title'] ?? '')), 'url' => $uri];
            }
        }
        $urlsParCle = [];
        foreach (($meta['groundingSupports'] ?? []) as $sup) {
            $seg = (string) ($sup['segment']['text'] ?? '');
            $ids = $sup['groundingChunkIndices'] ?? [];
            if ($seg === '' || !is_array($ids)) {
                continue;
            }
            if (preg_match_all('/"(1a|1b|1c|5a|5b|[2-9])"\s*:/', $seg, $m)) {
                foreach ($m[1] as $cle) {
                    foreach ($ids as $cid) {
                        if (isset($indexed[(int) $cid])) {
                            $urlsParCle[$cle][] = $indexed[(int) $cid];
                        }
                    }
                }
            }
        }
        foreach ($items as $cle => $item) {
            $refs = $urlsParCle[$cle] ?? [];
            $seen = [];
            foreach ($item['urls'] as $u) {
                $seen[$u] = true;
            }
            foreach ($refs as $r) {
                $seen[$r['url']] = true;
            }
            $merged = [];
            foreach (array_keys($seen) as $u) {
                $merged[] = ['label' => $this->linkLabel($u), 'url' => $u];
            }
            $item['refs'] = $merged;
            $items[$cle] = $item;
        }

        return $items;
    }

    private function linkLabel(string $url, string $title = ''): string
    {
        $host = (string) (parse_url($url, PHP_URL_HOST) ?? '');
        $host = preg_replace('/^www\./i', '', $host) ?? $host;
        if ($host === '' || str_contains($host, 'vertexaisearch.cloud.google.com')) {
            $t = trim($title);
            if ($t !== '') {
                return mb_strlen($t) > 42 ? mb_substr($t, 0, 39) . '…' : $t;
            }

            return 'Source web';
        }

        return $host;
    }

    /** Chemin absolu du fichier de conso déclaré dans le contrat. */
    public function statsFile(): string
    {
        return $this->labRoot . '/' . $this->contract()['consumption']['stats_file'];
    }

    /**
     * Enregistre une exécution dans le compteur de conso (stats.json).
     * Une lecture depuis le cache consomme 0 token (cache_hits++).
     *
     * @param array{prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int} $usage
     */
    public function recordConsumption(string $model, string $titre, string $interprete, array $usage, bool $fromCache = false): array
    {
        $file = $this->statsFile();
        $dir = dirname($file);
        if (!is_dir($dir)) {
            mkdir($dir, 0775, true);
        }
        $stats = $this->consumptionStats();
        $bucket = ['api_calls' => 0, 'cache_hits' => 0, 'prompt_tokens' => 0, 'candidates_tokens' => 0, 'thoughts_tokens' => 0, 'total_tokens' => 0];
        $m = array_merge($bucket, $stats['by_model'][$model] ?? []);
        $pTok = $fromCache ? 0 : (int) $usage['prompt_tokens'];
        $cTok = $fromCache ? 0 : (int) $usage['candidates_tokens'];
        $thTok = $fromCache ? 0 : (int) $usage['thoughts_tokens'];
        $tTok = $fromCache ? 0 : (int) $usage['total_tokens'];
        if ($fromCache) {
            $stats['totals']['cache_hits']++;
            $m['cache_hits']++;
        } else {
            $stats['totals']['api_calls']++;
            $stats['totals']['prompt_tokens'] += $pTok;
            $stats['totals']['candidates_tokens'] += $cTok;
            $stats['totals']['thoughts_tokens'] += $thTok;
            $stats['totals']['total_tokens'] += $tTok;
            $m['api_calls']++;
            $m['prompt_tokens'] += $pTok;
            $m['candidates_tokens'] += $cTok;
            $m['thoughts_tokens'] += $thTok;
            $m['total_tokens'] += $tTok;
        }
        $stats['by_model'][$model] = $m;
        $limit = (int) $this->contract()['consumption']['history_limit'];
        array_unshift($stats['history'], [
            'timestamp' => gmdate('c'),
            'titre' => $titre,
            'interprete' => $interprete,
            'model' => $model,
            'from_cache' => $fromCache,
            'prompt_tokens' => $pTok,
            'candidates_tokens' => $cTok,
            'thoughts_tokens' => $thTok,
            'total_tokens' => $tTok,
        ]);
        $stats['history'] = array_slice($stats['history'], 0, $limit);
        file_put_contents($file, json_encode($stats, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $stats;
    }

    /**
     * Importe un fichier stats.json externe (ex. compteur du script standalone)
     * comme base du compteur plateforme. Les entrées existantes sont remplacées.
     *
     * @return array{totals: array<string, int>, by_model: array<string, mixed>, history: list<mixed>}
     */
    public function importStatsFile(string $path): array
    {
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('Fichier de stats illisible : ' . $path);
        }
        $data = json_decode($raw, true);
        if (!is_array($data) || !isset($data['totals'])) {
            throw new \RuntimeException('Fichier de stats invalide : ' . $path);
        }
        $file = $this->statsFile();
        if (!is_dir(dirname($file))) {
            mkdir(dirname($file), 0775, true);
        }
        file_put_contents($file, json_encode($this->consumptionStatsNormalized($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

        return $this->consumptionStats();
    }

    /** @param array<string, mixed> $data */
    private function consumptionStatsNormalized(array $data): array
    {
        $default = $this->consumptionStats();

        return [
            'totals' => array_merge($default['totals'], is_array($data['totals'] ?? null) ? $data['totals'] : []),
            'by_model' => is_array($data['by_model'] ?? null) ? $data['by_model'] : [],
            'history' => is_array($data['history'] ?? null) ? array_values($data['history']) : [],
        ];
    }

    /** @return array{totals: array{api_calls: int, cache_hits: int, prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int}, by_model: array<string, mixed>, history: list<mixed>} */
    public function consumptionStats(): array
    {
        $default = [
            'totals' => ['api_calls' => 0, 'cache_hits' => 0, 'prompt_tokens' => 0, 'candidates_tokens' => 0, 'thoughts_tokens' => 0, 'total_tokens' => 0],
            'by_model' => [],
            'history' => [],
        ];
        $file = $this->statsFile();
        if (!is_file($file)) {
            return $default;
        }
        $raw = json_decode((string) file_get_contents($file), true);
        if (!is_array($raw) || !isset($raw['totals'])) {
            return $default;
        }

        return [
            'totals' => array_merge($default['totals'], is_array($raw['totals'] ?? null) ? $raw['totals'] : []),
            'by_model' => is_array($raw['by_model'] ?? null) ? $raw['by_model'] : [],
            'history' => is_array($raw['history'] ?? null) ? array_values($raw['history']) : [],
        ];
    }
}
