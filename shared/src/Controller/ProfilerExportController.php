<?php
declare(strict_types=1);
namespace Shared\Controller;

use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\KernelInterface;
use Symfony\Component\Routing\Attribute\Route;

final class ProfilerExportController
{
    #[Route('/_profiler-export', name: 'shared_profiler_export', methods: ['GET'])]
    public function export(Request $request, KernelInterface $kernel): Response
    {
        if ($kernel->getEnvironment() !== 'dev') {
            return new Response('Forbidden', 403);
        }
        $projectDir = $kernel->getProjectDir();
        $cacheDir = $kernel->getCacheDir();
        $appName = basename(dirname($cacheDir));
        $profilerDir = $cacheDir . '/profiler';
        $token = trim((string) $request->query->get('token', ''));

        $out = ["=== EZSTUDIO DIAGNOSTIC EXPORT ===", "UTC: " . gmdate('c'), "App: " . $appName, "Token: " . ($token ?: 'AUCUN'), ""];
        $logs = [$projectDir . '/var/log/' . $appName . '/dev.log'];
        $qDir = $projectDir . '/apps/ezs_lab/var/logs/profile-queue';
        if (is_dir($qDir)) {
            $ql = glob($qDir . '/*.log') ?: [];
            rsort($ql);
            $logs = array_merge($logs, array_slice($ql, 0, 2));
        }
        foreach ($logs as $f) {
            if (is_file($f)) {
                $out[] = "--- " . basename($f) . " ---";
                $out[] = implode("\n", self::tailLines($f, 45));
                $out[] = "";
            }
        }
        $out[] = "=== PROFIL SYMFONY ===";
        if ($token !== '' && preg_match('/^[a-f0-9]{6,16}$/i', $token)) {
            $pFile = $profilerDir . '/' . substr($token, -2, 2) . '/' . substr($token, -4, 2) . '/' . $token;
            if (is_file($pFile)) {
                $raw = (string) file_get_contents($pFile);
                $dec = @gzdecode($raw);
                $out[] = is_string($dec) ? $dec : $raw;
            }
        }
        $txt = preg_replace('/(TOKEN|SECRET|PASSWORD|KEY)(["\']?\s*[:=]\s*["\']?|";s:\d+:")([^"\'\r\n]+)/i', '$1$2[MASQUE]', implode("\n", $out)) ?? '';
        return new Response($txt, 200, ['Content-Type' => 'text/plain; charset=utf-8', 'Content-Disposition' => 'attachment; filename="profiler-' . $appName . '-' . ($token ?: 'log') . '.txt"']);
    }

    /** Lit uniquement les dernières $n lignes d'un fichier, sans charger tout le fichier en mémoire. */
    private static function tailLines(string $file, int $n): array
    {
        $fp = @fopen($file, 'rb');
        if (!is_resource($fp)) { return []; }
        $size = (int) @filesize($file);
        $chunk = 8192;
        $buffer = '';
        $pos = $size;
        while ($pos > 0 && substr_count($buffer, "\n") <= $n) {
            $read = min($chunk, $pos);
            $pos -= $read;
            fseek($fp, $pos);
            $buffer = stream_get_contents($fp, $read) . $buffer;
        }
        fclose($fp);
        $lines = preg_split('/\r\n|\r|\n/', trim($buffer));
        return array_slice($lines, -$n);
    }
}