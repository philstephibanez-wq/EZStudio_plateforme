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
        self::assertCount(11, $engine['grid']['items']);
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
        self::assertCount(12, $lines, 'items 1 + 1a..9 attendus');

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

        // Types attendus par validate_expertise.py / engine.py
        self::assertIsArray($byId['1']['valeur']);
        self::assertSame('Leonard Cohen', $byId['1a']['valeur']);
        self::assertEquals(280, $byId['2']['valeur'], '4:40 doit être converti en secondes');
        self::assertSame('4/4', $byId['3']['valeur']);
        self::assertEquals(['bpm' => 133, 'unite' => 'noire'], $byId['4']['valeur']);
        self::assertIsString($byId['5']['valeur']);
        self::assertIsString($byId['6']['valeur']);
        self::assertIsString($byId['7']['valeur']);
        self::assertIsArray($byId['8']['valeur']);
        self::assertIsArray($byId['9']['valeur']);
        self::assertContains('batterie', $byId['9']['valeur']);

        // Toute valeur non nulle doit avoir au moins une source HTTPS valide.
        foreach ($byId as $id => $row) {
            if ($row['valeur'] !== null) {
                self::assertNotEmpty($row['sources'], 'item ' . $id . ' sans source');
            }
            foreach ($row['sources'] as $url) {
                self::assertStringStartsWith('https://', $url, 'source non HTTPS : ' . $url);
            }
        }
    }

    public function testNonDocumentedValueWithoutSourceBecomesNull(): void
    {
        $client = $this->client();
        $items = $client->normalizeGrid([
            '1a' => ['statut' => 'NON DOCUMENTAIRE', 'valeur' => 'Non confirmé', 'detail' => 'estimation', 'urls' => []],
        ]);
        $jsonl = $client->gridToJsonl($items, ['titre' => 'X', 'interprete' => 'Y']);
        $byId = [];
        foreach (array_filter(explode("\n", trim($jsonl))) as $line) {
            $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
            $byId[$row['item_id']] = $row;
        }
        self::assertNull($byId['1a']['valeur'], 'une valeur sans source doit passer à null (contrat JSONL)');
        self::assertSame([], $byId['1a']['sources']);
    }
}
