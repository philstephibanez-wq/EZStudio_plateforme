<?php
declare(strict_types=1);

namespace Ezs\Web\Module\Infrastructure\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Observable web ports and local kernel availability. Aucun chemin d'installation ni port en dur. */
final class WebHardPingController
{
    use DevLocalAccess;

    /**
     * Sites sondés, 100 % dérivés de l'environnement :
     * - racine DEV = répertoire du projet courant (pas de H:\... en dur)
     * - racine PROD = env EZS_PROD_ROOT
     * - ports = env EZS_DEV_PORT / EZS_PROD_PORT (défaut 8000 / 8100)
     * - hôtes = dérivés de EZS_PUBLIC_DOMAIN / EZS_PROD_PUBLIC_DOMAIN
     */
    private static function sites(): array
    {
        $devRoot = dirname(__DIR__, 6);
        $devPort = (int) (getenv('EZS_DEV_PORT') ?: 8000);
        $prodPort = (int) (getenv('EZS_PROD_PORT') ?: 8100);
        $prodRoot = (string) (getenv('EZS_PROD_ROOT') ?: '');
        $domain = strtolower((string) (getenv('EZS_PUBLIC_DOMAIN') ?: 'ezstudio.local'));
        $prodDomain = strtolower((string) (getenv('EZS_PROD_PUBLIC_DOMAIN') ?: 'ezscore.logandplay.com'));

        return [
            'dev' => ['ports' => [$devPort], 'root' => $devRoot, 'host' => 'dev.' . $domain, 'page' => 'http://127.0.0.1:' . $devPort . '/', 'flag' => 'var/maintenance.dev.on'],
            'lab' => ['ports' => [$devPort], 'root' => $devRoot, 'host' => 'lab.' . $domain, 'page' => 'http://127.0.0.1:' . $devPort . '/', 'flag' => 'var/maintenance.dev.on'],
            'prod' => ['ports' => [$prodPort], 'root' => $prodRoot, 'host' => $prodDomain, 'page' => 'http://127.0.0.1:' . $prodPort . '/', 'flag' => 'var/maintenance.prod.on'],
        ];
    }

    public static function definitions(): array { return self::sites(); }

    private static function tcp(int $port): bool
    {
        $socket = @stream_socket_client('tcp://127.0.0.1:' . $port, $errNo, $errStr, 0.4, STREAM_CLIENT_CONNECT);
        if (!is_resource($socket)) return false;
        fclose($socket);
        return true;
    }

    private static function http(string $page, string $host, int $port): array
    {
        $ctx = stream_context_create(['http' => ['method' => 'GET', 'timeout' => 1.0, 'ignore_errors' => true, 'header' => 'Host: ' . $host . ':' . $port . "\r\n"]]);
        $body = @file_get_contents($page, false, $ctx);
        $status = 0;
        foreach ($http_response_header ?? [] as $h) {
            if (preg_match('#^HTTP/\S+\s+(\d{3})#', $h, $m)) { $status = (int) $m[1]; }
        }
        return ['status' => $status, 'reachable' => $status > 0, 'bytes' => $body === false ? null : strlen($body)];
    }

    private static function probeKernel(array $definition, bool $portOpen): array
    {
        if (!$portOpen) {
            return ['status' => null, 'reachable' => false, 'bytes' => null, 'maintenance_marker' => false];
        }
        $maintFile = $definition['root'] !== '' && is_file($definition['root'] . '/' . $definition['flag']);
        $http = self::http($definition['page'], $definition['host'], $definition['ports'][0]);
        if ($maintFile) {
            $http['maintenance_marker'] = true;
            if ($http['status'] !== 503) { $http['status'] = 503; }
        } else {
            $http['maintenance_marker'] = false;
        }
        return $http;
    }

    public static function classify(array $ports, array $http, bool $maintenance): string
    {
        $portOk = !in_array(false, $ports, true);
        if ($portOk && isset($http['status']) && $http['status'] >= 200 && $http['status'] < 400) return 'OK';
        if ($maintenance && $portOk && ($http['status'] ?? null) === 503) return 'MAINTENANCE';
        return 'ECHEC';
    }

    #[Route('/api/v2/infrastructure/web-hard-ping', name: 'ezs_web_hard_ping', methods: ['GET'])]
    public function index(Request $request): JsonResponse
    {
        if (!self::allowedRequest($request))
            return new JsonResponse(['error' => 'forbidden'], 403);
        $results = [];
        foreach (self::sites() as $site => $definition) {
            $ports = [];
            foreach ($definition['ports'] as $p) $ports[(string)$p] = self::tcp($p);
            $http = self::probeKernel($definition, $ports[(string)$definition['ports'][0]] ?? false);
            $maint = ($http['maintenance_marker'] ?? false) === true;
            $results[$site] = ['ports' => $ports, 'http' => $http, 'state' => self::classify($ports, $http, $maint), 'host' => $definition['host'], 'page' => $definition['page']];
        }
        return new JsonResponse(['schema' => 'ezs.web_hard_ping.v1', 'captured_utc' => gmdate('c'), 'sites' => $results], 200, ['Cache-Control' => 'no-store']);
    }
}
