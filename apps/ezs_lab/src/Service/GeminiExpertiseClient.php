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
    private const GRID_KEYS = ['1a', '1b', '1c', '2', '3', '4', '5', '6', '7', '8', '9'];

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
     *   items: array<string, array{statut: string, valeur: string, detail: string, refs: array<int, array{label: string, url: string}>}>,
     *   sources: array<int, array{title: string, label: string, url: string}>,
     *   usage: array{prompt_tokens: int, candidates_tokens: int, thoughts_tokens: int, total_tokens: int},
     *   model: string
     * }
     */
    public function document(string $titre, string $interprete, string $duree = '', ?string $model = null, ?string $systemInstruction = null): array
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
     * Normalise la grille brute retournée par le modèle en items 1a..9 typés
     * (statut/valeur/detail/urls). Pur : aucun accès réseau ni disque.
     *
     * @param array<string, mixed> $fiche
     * @return array<string, array{statut: string, valeur: string, detail: string, urls: list<string>}>
     */
    public function normalizeGrid(array $fiche): array
    {
        $items = [];
        foreach (self::GRID_KEYS as $key) {
            $item = $fiche[$key] ?? null;
            $urls = [];
            if (is_array($item) && isset($item['urls']) && is_array($item['urls'])) {
                foreach ($item['urls'] as $u) {
                    if (is_string($u) && $this->isHttpsUrl($u)) {
                        $urls[] = $u;
                    }
                }
            }
            $items[$key] = [
                'statut' => is_array($item) && ($item['statut'] ?? null) === 'DOCUMENTAIRE' ? 'DOCUMENTAIRE' : 'NON DOCUMENTAIRE',
                'valeur' => is_array($item) && isset($item['valeur']) && is_string($item['valeur']) ? $item['valeur'] : 'Non confirmé',
                'detail' => is_array($item) && isset($item['detail']) && is_string($item['detail']) ? $item['detail'] : 'Clé absente de la réponse.',
                'urls' => array_values(array_unique($urls)),
            ];
        }

        return $items;
    }

    /**
     * Convertit la grille normalisée en JSONL item-par-ligne (items « 1 » + 1a..9),
     * en appliquant le mapping jsonl_type déclaré dans le contrat.
     * Pur : testable hors ligne, c'est le cœur du moteur déclaratif.
     *
     * @param array<string, array{statut: string, valeur: string, detail: string, refs?: list<array{label: string, url: string}>, urls?: list<string>}> $items
     * @param array{titre: string, interprete: string, duree?: string} $identity
     */
    public function gridToJsonl(array $items, array $identity): string
    {
        $types = [];
        foreach ($this->contract()['grid']['items'] as $decl) {
            $types[(string) $decl['id']] = (string) $decl['jsonl_type'];
        }

        $globalUrls = [];
        foreach ($items as $item) {
            foreach (($item['refs'] ?? $item['urls'] ?? []) as $ref) {
                $url = is_array($ref) ? (string) ($ref['url'] ?? '') : (string) $ref;
                if ($this->isHttpsUrl($url)) {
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
            $item = $items[$key] ?? ['statut' => 'NON DOCUMENTAIRE', 'valeur' => '', 'detail' => '', 'urls' => []];
            $urls = [];
            foreach (($item['refs'] ?? $item['urls'] ?? []) as $ref) {
                $url = is_array($ref) ? (string) ($ref['url'] ?? '') : (string) $ref;
                if ($this->isHttpsUrl($url)) {
                    $urls[$url] = true;
                }
            }
            $urls = array_keys($urls);
            $statut = $item['statut'] === 'DOCUMENTAIRE' ? 'DOCUMENTAIRE' : 'NON DOCUMENTAIRE';
            $valeur = $this->convertValue($types[$key] ?? 'plain', (string) ($item['valeur'] ?? ''));
            // Contrat JSONL : une valeur non nulle exige au moins une source HTTPS.
            if ($valeur !== null && $urls === []) {
                $valeur = null;
            }
            $commentaire = $statut . ' — ' . (string) ($item['detail'] ?? '');
            $lines[] = $this->jsonlLine($key, $valeur, $urls, $commentaire);
        }

        return implode("\n", $lines) . "\n";
    }

    /** Convertit une valeur texte de la grille selon le type JSONL déclaré. Pur. */
    private function convertValue(string $type, string $raw): mixed
    {
        $raw = trim($raw);
        if ($raw === '' || mb_strtolower($raw, 'UTF-8') === 'non confirmé') {
            return null;
        }
        switch ($type) {
            case 'duration_seconds':
                return $this->parseDurationSeconds($raw);
            case 'tempo':
                return $this->parseTempo($raw);
            case 'list':
                return $this->parseList($raw);
            case 'meter':
            case 'plain':
            case 'genre':
            case 'credit':
            default:
                return $raw;
        }
    }

    /** « 4:40 », « 4 min 40 s », « 280 s », « 4.5 min » → secondes (nombre > 0) ou null. */
    private function parseDurationSeconds(string $raw): ?float
    {
        if (preg_match('/^(\d{1,3})\s*:\s*(\d{1,2})\s*:\s*(\d{1,2})$/', $raw, $m)) {
            // h:mm:ss
            $s = (int) $m[1] * 3600 + (int) $m[2] * 60 + (int) $m[3];

            return $s > 0 ? (float) $s : null;
        }
        if (preg_match('/^(\d{1,4})\s*:\s*(\d{1,2})$/', $raw, $m)) {
            // mm:ss (durée musicale usuelle)
            $s = (int) $m[1] * 60 + (int) $m[2];

            return $s > 0 ? (float) $s : null;
        }
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(?:s|sec|secondes?)\b/i', $raw, $m)) {
            $s = (float) str_replace(',', '.', $m[1]);

            return $s > 0 ? $s : null;
        }
        if (preg_match('/^(\d+(?:[.,]\d+)?)\s*(?:min|minutes?)\s*(?:(\d{1,2})\s*(?:s|sec|secondes?)?)?/i', $raw, $m)) {
            $s = (float) str_replace(',', '.', $m[1]) * 60 + (float) ($m[2] ?? 0);

            return $s > 0 ? $s : null;
        }
        if (is_numeric($raw)) {
            $s = (float) $raw;

            return $s > 0 ? $s : null;
        }

        return null;
    }

    /** « 133 BPM (noire) » → {bpm: 133, unite: « noire »} ou null. */
    private function parseTempo(string $raw): ?array
    {
        if (!preg_match('/(\d+(?:[.,]\d+)?)\s*(?:bpm|battements)/i', $raw, $m)) {
            return null;
        }
        $bpm = (float) str_replace(',', '.', $m[1]);
        if ($bpm <= 0) {
            return null;
        }
        $unite = 'noire';
        if (preg_match('/(noire|croche|blanche|ronde|double.?croche|pointée|pointed|beat|mesure)/iu', $raw, $u)) {
            $unite = mb_strtolower($u[1], 'UTF-8');
        }

        return ['bpm' => $bpm, 'unite' => $unite];
    }

    /** Découpe une énumération texte en liste de libellés. */
    private function parseList(string $raw): array
    {
        $parts = preg_split('/\s*[;,]\s*|\s+\/\s+|\s+et\s+/u', $raw) ?: [];
        $out = [];
        foreach ($parts as $p) {
            $p = trim((string) $p);
            if ($p !== '') {
                $out[] = $p;
            }
        }

        return $out !== [] ? $out : [$raw];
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
            if (!$this->isHttpsUrl($uri) || isset($seen[$uri])) {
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
     * @param array<string, array{statut: string, valeur: string, detail: string, urls: list<string>}> $items
     * @return array<string, array{statut: string, valeur: string, detail: string, urls: list<string>, refs: list<array{label: string, url: string}>>>
     */
    private function attachGroundingRefs(array $decoded, array $items): array
    {
        $meta = $decoded['candidates'][0]['groundingMetadata'] ?? [];
        $chunks = $meta['groundingChunks'] ?? [];
        $indexed = [];
        foreach ($chunks as $idx => $chunk) {
            $uri = trim((string) ($chunk['web']['uri'] ?? ''));
            if ($this->isHttpsUrl($uri)) {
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
            if (preg_match_all('/"(1a|1b|1c|[2-9])"\s*:/', $seg, $m)) {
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
