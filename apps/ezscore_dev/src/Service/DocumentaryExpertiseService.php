<?php

declare(strict_types=1);

namespace EZStudioDev\Service;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class DocumentaryExpertiseService
{
    private const ITEM_IDS = ['1a', '1b', '1c', '2', '3', '4', '5', '6', '7', '8', '9'];

    public function __construct(
        private readonly HttpClientInterface $http,
        #[Autowire('%env(default:gemini_api_key_default:GEMINI_API_KEY)%')]
        private readonly string $apiKey,
        #[Autowire('%env(default:gemini_model_default:GEMINI_MODEL)%')]
        private readonly string $model,
    ) {
    }

    public function document(string $title, string $artist, string $duration = ''): array
    {
        if (trim($this->apiKey) === '') {
            throw new \RuntimeException('La variable GEMINI_API_KEY est absente de la configuration locale.');
        }

        $url = sprintf(
            'https://generativelanguage.googleapis.com/v1beta/models/%s:generateContent',
            rawurlencode($this->model),
        );

        $response = $this->http->request('POST', $url, [
            'headers' => ['x-goog-api-key' => $this->apiKey],
            'timeout' => 75,
            'json' => [
                'systemInstruction' => ['parts' => [['text' => $this->systemPrompt()]]],
                'contents' => [[
                    'role' => 'user',
                    'parts' => [['text' => json_encode([
                        'titre' => trim($title),
                        'interprete' => trim($artist),
                        'duree_fournie' => trim($duration) !== '' ? trim($duration) : null,
                    ], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]],
                ]],
                'tools' => [['google_search' => new \stdClass()]],
                'generationConfig' => ['temperature' => 0.1, 'responseMimeType' => 'application/json'],
            ],
        ]);

        $status = $response->getStatusCode();
        $payload = $response->toArray(false);
        if ($status < 200 || $status >= 300) {
            $message = $payload['error']['message'] ?? 'Réponse API Gemini invalide.';
            throw new \RuntimeException(sprintf('Gemini HTTP %d : %s', $status, $message));
        }

        $parts = $payload['candidates'][0]['content']['parts'] ?? [];
        $responseText = null;
        foreach ($parts as $part) {
            if (is_string($part['text'] ?? null) && trim($part['text']) !== '') {
                $responseText = trim($part['text']);
                break;
            }
        }
        if ($responseText === null) {
            throw new \RuntimeException('Gemini n’a retourné aucun contenu exploitable.');
        }

        $responseText = preg_replace('/^\x60{3}(?:json)?\s*|\s*\x60{3}$/i', '', $responseText) ?? $responseText;
        $data = json_decode(trim($responseText), true, 512, JSON_THROW_ON_ERROR);
        if (!is_array($data)) {
            throw new \RuntimeException('La réponse Gemini ne contient pas un objet JSON.');
        }

        $items = [];
        foreach (self::ITEM_IDS as $id) {
            $item = $data[$id] ?? [];
            $sources = array_values(array_unique(array_filter(
                is_array($item['sources'] ?? null) ? $item['sources'] : [],
                static fn ($source): bool => is_string($source) && filter_var($source, FILTER_VALIDATE_URL) && str_starts_with($source, 'https://'),
            )));
            $status = (string) ($item['statut'] ?? 'RECHERCHE INSUFFISANTE');
            if (!in_array($status, ['DOCUMENTAIRE', 'NON DOCUMENTAIRE', 'NON DOCUMENTÉ', 'RECHERCHE INSUFFISANTE'], true)) {
                $status = 'RECHERCHE INSUFFISANTE';
            }
            $items[$id] = [
                'statut' => $status,
                'valeur' => is_scalar($item['valeur'] ?? null) ? (string) $item['valeur'] : 'Non établi',
                'detail' => is_scalar($item['detail'] ?? null) ? (string) $item['detail'] : 'Aucune justification fournie.',
                'sources' => $sources,
            ];
        }

        $grounding = $payload['candidates'][0]['groundingMetadata']['groundingChunks'] ?? [];
        $groundingSources = [];
        foreach ($grounding as $chunk) {
            $uri = $chunk['web']['uri'] ?? null;
            $sourceTitle = $chunk['web']['title'] ?? null;
            if (is_string($uri) && str_starts_with($uri, 'https://')) {
                $groundingSources[$uri] = ['url' => $uri, 'titre' => is_string($sourceTitle) ? $sourceTitle : $uri];
            }
        }

        return [
            'titre' => trim($title),
            'interprete' => trim($artist),
            'duree' => trim($duration) !== '' ? trim($duration) : null,
            'modele' => $this->model,
            'items' => $items,
            'sources_recherche' => array_values($groundingSources),
            'timestamp' => gmdate('c'),
        ];
    }

    private function systemPrompt(): string
    {
        return <<<'PROMPT'
Tu es un documentaliste musical rigoureux. Recherche sur le Web avec Google Search et documente l'enregistrement exact désigné par le titre, l'interprète et, si fournie, la durée.

Retourne exclusivement un objet JSON avec les clés 1a, 1b, 1c, 2, 3, 4, 5, 6, 7, 8, 9. Chaque objet item contient exactement :
- statut : DOCUMENTAIRE, NON DOCUMENTAIRE, NON DOCUMENTÉ ou RECHERCHE INSUFFISANTE
- valeur : chaîne concise
- detail : justification précise, version concernée et limites
- sources : tableau d'URL HTTPS réellement consultées et soutenant directement cette valeur

Items : 1a parolier ; 1b compositeur ; 1c arrangeur ; 2 durée ; 3 mesure ; 4 tempo avec BPM et unité ; 5 tonalité ; 6 genre/sous-genre ; 7 voix principale ; 8 autres voix ; 9 instruments réellement présents sur l'enregistrement.

Règles :
1. Distingue la composition, l'arrangement, la production, la direction musicale et l'interprétation. Un crédit de production ou d'orchestre ne prouve pas un crédit d'arrangeur.
2. Identifie la version exacte. Ne mélange pas album, single, remaster, live, reprise ou édition différente.
3. Une plateforme de streaming qui ne publie pas le crédit ne prouve pas ce crédit. Une source doit soutenir directement l'affirmation.
4. N'invente jamais une source, un crédit, une durée, une mesure, un tempo, une tonalité, une tessiture ou un instrument.
5. Pour 1a à 1c : DOCUMENTAIRE uniquement si le rôle exact est attesté ; NON DOCUMENTÉ si la recherche a été suffisamment menée mais qu'aucune attribution fiable n'est trouvée ; RECHERCHE INSUFFISANTE si la couverture documentaire est trop faible.
6. Pour 2 à 9 : NON DOCUMENTAIRE si la valeur est une estimation ou une analyse sans preuve externe ; RECHERCHE INSUFFISANTE si aucune source exploitable n'a été trouvée. Ne présente pas une estimation comme un fait documentaire.
7. Pour la durée, indique la référence discographique et compare la durée fournie sans considérer un écart d'une seconde comme une preuve d'identité.
8. Pour tempo, précise l'unité de pulsation. Pour tonalité, signale les modulations. Pour voix/instruments, distingue les crédits de session des éléments réellement audibles si la source ne permet pas de trancher.
9. Si une valeur est inconnue, écris "Non établi" et explique pourquoi.
10. Les sources doivent être des URL HTTPS brutes, sans Markdown. Pas de source générale si elle ne soutient pas l'item.
PROMPT;
    }
}
