<?php

declare(strict_types=1);

namespace App\Tests\Service;

use EZSLab\Service\ExpertiseEngineRegistry;
use EZSLab\Service\GeminiExpertiseClient;
use PHPUnit\Framework\TestCase;

/**
 * Contrat offline du moteur d'expertise déclaratif « gemini » :
 * le contrat est valide (empreinte sha256) et la conversion grille → JSONL
 * produit un flux item-par-ligne conforme à validate_expertise.py.
 */
final class GeminiExpertiseEngineTest extends TestCase
{
    private function client(): GeminiExpertiseClient
    {
        $labRoot = dirname(__DIR__, 2) . '/apps/ezs_lab';

        return new GeminiExpertiseClient(new ExpertiseEngineRegistry(), $labRoot);
    }

    public function testContractIsValidAndDeclaresGeminiEngine(): void
    {
        $registry = new ExpertiseEngineRegistry();
        $engine = $registry->get('gemini');
        self::assertSame('ezstudio.expertise.engine.v1', $engine['schema']);
        self::assertSame('gemini', $engine['engine']);
        self::assertSame('profile_gemini', $engine['job_kind']);
        self::assertSame('gemini-3.8-flash', $engine['api']['default_model']);
        self::assertSame('GEMINI_API_KEY', $engine['api']['key_env']);
        self::assertSame([], ExpertiseEngineRegistry::validate($engine), 'contrat gemini invalide');
        self::assertCount(13, $engine['grid']['items']); // 1a..9 + 5a/5b
    }

    public function testGridToJsonlProducesContractCompliantJsonl(): void
    {
        $fixture = json_decode(
            (string) file_get_contents(dirname(__DIR__, 2) . '/apps/ezs_lab/tests/contracts/gemini_fixture.json'),
            true,
            512,
            JSON_THROW_ON_ERROR
        );
        $client = $this->client();
        $items = $client->normalizeGrid($fixture['items']);
        $jsonl = $client->gridToJsonl($items, [
            'titre' => 'Dance me to the end of love',
            'interprete' => 'Léonard cohen',
            'duree' => null,
        ]);

        $lines = array_values(array_filter(explode("\n", trim($jsonl))));
        self::assertCount(14, $lines, 'item 1 + 1a..9 + 5a/5b attendus');

        $byId = [];
        foreach ($lines as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('item_id', $row);
            self::assertArrayHasKey('valeur', $row);
            self::assertIsArray($row['sources']);
            self::assertArrayNotHasKey($row['item_id'], $byId, 'item dupliqué : ' . $row['item_id']);
            $byId[$row['item_id']] = $row;
        }

        foreach (['1', '1a', '1b', '1c', '2', '3', '4', '5', '6', '7', '8', '9'] as $id) {
            self::assertArrayHasKey($id, $byId, 'item manquant : ' . $id);
        }

        // Types canoniques attendus par validate_expertise.py / engine.py,
        // transmis tels quels (aucun cast côté système).
        self::assertIsArray($byId['1']['valeur']);
        self::assertSame(['Leonard Cohen'], $byId['1a']['valeur']);
        self::assertSame(['Leonard Cohen'], $byId['1b']['valeur']);
        self::assertSame(['John Lissauer'], $byId['1c']['valeur']);
        self::assertSame(280, $byId['2']['valeur']);
        self::assertSame(['numerator' => 4, 'denominator' => 4], $byId['3']['valeur']);
        self::assertSame(['bpm' => 133, 'unit' => 'noire'], $byId['4']['valeur']);
        self::assertSame(['tonic' => 'Sol', 'mode' => 'mineur'], $byId['5']['valeur']);
        self::assertSame(['Chanson', 'Folk pop', 'Klezmer'], $byId['6']['valeur']);
        self::assertSame("Voix d’homme (baryton grave)", $byId['7']['valeur']);
        self::assertIsArray($byId['8']['valeur']);
        self::assertIsArray($byId['9']['valeur']);
        self::assertContains('Batterie', $byId['9']['valeur']);

        // Aucun statut documentaire dans le commentaire : detail seul.
        foreach ($byId as $id => $row) {
            self::assertStringNotContainsStringIgnoringCase('DOCUMENTAIRE', (string) $row['commentaire'], 'item ' . $id);
            foreach ($row['sources'] as $url) {
                self::assertStringStartsWith('https://', $url, 'source non HTTPS : ' . $url);
            }
        }
    }

    public function testNoCastValuePassedThroughVerbatim(): void
    {
        $client = $this->client();
        // valeur null avec urls vides : AUCUNE coercition (reste null, sources vides)
        // valeur d'un mauvais type : transmise telle quelle, c'est le validateur qui rejette.
        $items = $client->normalizeGrid([
            '1a' => ['valeur' => null, 'detail' => 'aucune source', 'urls' => []],
            '3' => ['valeur' => '12/8', 'detail' => 'chaîne au lieu d\u2019objet', 'urls' => ['https://example.com/x']],
        ]);
        $jsonl = $client->gridToJsonl($items, ['titre' => 'X', 'interprete' => 'Y']);
        $byId = [];
        foreach (array_filter(explode("\n", trim($jsonl))) as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $byId[$row['item_id']] = $row;
        }
        self::assertNull($byId['1a']['valeur']);
        self::assertSame([], $byId['1a']['sources']);
        self::assertSame('12/8', $byId['3']['valeur'], 'aucun cast : la valeur est émise telle quelle');
    }
}
