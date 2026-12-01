<?php

declare(strict_types=1);

namespace Ezs\Web\Module\Coordination\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;

/**
 * Shared JSON reply for Queue REST controllers.
 * Every answer is private, never cached and never sniffed.
 */
trait JsonReply
{
    /**
     * @param array<string, mixed>  $data
     * @param array<string, string> $headers extra headers merged over the defaults
     */
    private static function reply(array $data, int $status = 200, array $headers = []): JsonResponse
    {
        return new JsonResponse($data, $status, $headers + [
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }
}
