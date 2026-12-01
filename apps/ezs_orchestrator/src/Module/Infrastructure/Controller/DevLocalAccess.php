<?php
declare(strict_types=1);

namespace Ezs\Web\Module\Infrastructure\Controller;

use Shared\Runtime\Environment;
use Symfony\Component\HttpFoundation\Request;

/** Garde unique DEV localhost (environnement + hôte + IP) partagée par les contrôleurs infrastructure. */
trait DevLocalAccess
{
    public static function allowed(string $environment, string $host, string $ip): bool
    {
        return $environment === 'dev'
            && in_array($host, ['127.0.0.1', 'localhost', 'orchestrator.ezstudio.local'], true)
            && in_array($ip, ['127.0.0.1', '::1'], true);
    }

    private static function allowedRequest(Request $request): bool
    {
        return self::allowed(Environment::appEnv(),
            $request->getHost(), (string) $request->getClientIp());
    }
}
