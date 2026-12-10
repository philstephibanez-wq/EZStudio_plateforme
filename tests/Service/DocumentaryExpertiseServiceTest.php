<?php

declare(strict_types=1);

namespace App\Tests\Service;

use EZStudioDev\Service\DocumentaryExpertiseService;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Contracts\HttpClient\HttpClientInterface;

final class DocumentaryExpertiseServiceTest extends TestCase
{
    public function testServiceRequiresApiKeyBeforeMakingNetworkRequest(): void
    {
        $client = $this->createMock(HttpClientInterface::class);
        $client->expects(self::never())->method('request');
        $service = new DocumentaryExpertiseService($client, '', 'gemini-4-hydrogen');

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('GEMINI_API_KEY');
        $service->document('My Sweet Lord', 'George Harrison', '4:40');
    }

    public function testItNormalizesAllItemsAndKeepsRecordingIdentity(): void
    {
        $items = [];
        foreach (['1a', '1b', '1c', '2', '3', '4', '5', '6', '7', '8', '9'] as $id) {
            $items[$id] = [
                'statut' => 'DOCUMENTAIRE',
                'valeur' => 'Test',
                'detail' => 'Source directe.',
                'sources' => ['https://example.org/source', 'http://invalid.example/source'],
            ];
        }
        $body = [
            'candidates' => [[
                'content' => ['parts' => [['text' => json_encode($items, JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)]]],
                'groundingMetadata' => ['groundingChunks' => [[
                    'web' => ['uri' => 'https://example.org/grounding', 'title' => 'Source Grounding'],
                ]]],
            ]],
        ];
        $client = new MockHttpClient(new MockResponse(json_encode($body, JSON_THROW_ON_ERROR)));
        $service = new DocumentaryExpertiseService($client, 'test-key', 'gemini-test');

        $result = $service->document('My Sweet Lord', 'George Harrison', '4:40');

        self::assertSame('My Sweet Lord', $result['titre']);
        self::assertSame('George Harrison', $result['interprete']);
        self::assertSame('4:40', $result['duree']);
        self::assertCount(11, $result['items']);
        self::assertSame(['https://example.org/source'], $result['items']['1a']['sources']);
        self::assertSame('https://example.org/grounding', $result['sources_recherche'][0]['url']);
    }
}
