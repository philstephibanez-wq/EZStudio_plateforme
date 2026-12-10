<?php

declare(strict_types=1);

namespace App\Tests\Service;

use EZStudioDev\Service\DocumentaryExpertiseService;
use PHPUnit\Framework\TestCase;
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
}
