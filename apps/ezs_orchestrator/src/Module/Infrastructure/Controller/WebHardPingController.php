<?php
declare(strict_types=1);

namespace Ezs\Web\Module\Infrastructure\Controller;

use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Observable web ports and local kernel availability. DEV/LAB sur 8000 (racine DEV), PROD sur 8100 (racine PROD). */
final class WebHardPingController
{
    use DevLocalAccess;

    private const SITES = [
        'dev' => ['ports' => [8000], 'root' => 'H:\EZStudio_plateforme_DEV', 'host' => 'dev.ezstudio.local', 'page' => 'http://127.0.0.1:8000/', 'flag' => 'var/maintenance.dev.on'],
        'lab' => ['ports' => [8000], 'root' => 'H:\EZStudio_plateforme_DEV', 'host' => 'lab.ezstudio.local', 'page' => 'http://127.0.0.1:8000/', 'flag' => 'var/maintenance.dev.on'],
        'prod' => ['ports' => [8100], 'root' => 'H:\EZStudio_plateforme_PROD', 'host' => 'ezscore.logandplay.com', 'page' => 'http://127.0.0.1:8100/', 'flag' => 'var/maintenance.prod.on'],
    ];

    public static function definitions(): array { return self::SITES; }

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
        $maintFile = is_file($definition['root'] . '/' . $definition['flag']);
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
        foreach (self::SITES as $site => $definition) {
            $ports = [];
            foreach ($definition['ports'] as $p) $ports[(string)$p] = self::tcp($p);
            $http = self::probeKernel($definition, $ports[(string)$definition['ports'][0]] ?? false);
            $maint = ($http['maintenance_marker'] ?? false) === true;
            $results[$site] = ['ports' => $ports, 'http' => $http, 'state' => self::classify($ports, $http, $maint), 'host' => $definition['host'], 'page' => $definition['page']];
        }
        return new JsonResponse(['schema' => 'ezs.web_hard_ping.v1', 'captured_utc' => gmdate('c'), 'sites' => $results], 200, ['Cache-Control' => 'no-store']);
    }
}
