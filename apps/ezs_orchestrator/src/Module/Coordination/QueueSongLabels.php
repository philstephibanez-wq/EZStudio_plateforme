<?php

declare(strict_types=1);

namespace Ezs\Web\Module\Coordination;

use Symfony\Component\Process\Process;

/** Reads LAB-owned labels through its public Symfony CLI, not through its database. */
final class QueueSongLabels
{
    /** @return array<int,string> */
    public static function parse(string $json): array
    {
        if (strlen($json) > 32768) {
            throw new \InvalidArgumentException('queue_labels_payload_too_large');
        }
        $data = json_decode($json, true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($data) || ($data['schema'] ?? null) !== 'ezstudio.lab.queue-labels.v1'
            || !is_array($data['labels'] ?? null)) {
            throw new \InvalidArgumentException('queue_labels_contract_invalid');
        }
        $labels = [];
        foreach ($data['labels'] as $jobId => $name) {
            if (!ctype_digit((string) $jobId) || (int) $jobId < 1
                || !is_string($name) || mb_strlen($name) > 300) {
                continue;
            }
            $labels[(int) $jobId] = $name;
        }
        return $labels;
    }

    /** @param list<int> $ids @return array<int,string> */
    public static function readSongs(array $ids): array
    {
        $ids = array_values(array_unique(array_filter($ids, static fn($v)=>is_int($v)&&$v>0)));
        if (!$ids || count($ids)>100) return [];
        $root = dirname(__DIR__, 5);
        $started = microtime(true);
        sort($ids);
        // R1: plus de sous-processus PHP par lecture — cache fichier 30 s + HTTP GET
        // vers l'endpoint interne du lab (communication inter-sites propre).
        $cacheFile = $root . '/var/cache/orchestrator/song_labels_' . md5(implode(',', $ids)) . '.json';
        $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && (microtime(true) - (float) ($cached['at'] ?? 0)) < 30.0 && is_array($cached['labels'] ?? null)) {
            return $cached['labels'];
        }
        $token = self::resolveLabToken($root);
        if ($token === '') {
            self::songLabelTrace('token_missing', count($ids), $started);
            return [];
        }
        try {
            $url = 'http://127.0.0.1:8000/internal/analysis/desktop/song-labels?ids=' . implode(',', $ids);
            $labHost = 'lab.' . strtolower((string) (getenv('EZS_PUBLIC_DOMAIN') ?: 'ezstudio.local'));
            $context = stream_context_create(['http' => [
                'method' => 'GET',
                'header' => "X-EZScore-Analysis-Token: $token\r\nAccept: application/json\r\nHost: $labHost",
                'timeout' => 2,
                'ignore_errors' => true,
            ]]);
            $body = @file_get_contents($url, false, $context);
            if (!is_string($body) || strlen($body) > 130000) {
                self::songLabelTrace('http_failed', count($ids), $started);
                return [];
            }
            $data = json_decode($body, true, 8, JSON_THROW_ON_ERROR);
            if (($data['schema'] ?? null) !== 'ezstudio.lab.song-labels.v2' || !is_array($data['labels'] ?? null)) {
                self::songLabelTrace('contract_invalid', count($ids), $started);
                return [];
            }
            $out = [];
            foreach ($ids as $id) {
                $name = $data['labels'][$id] ?? null;
                if (is_string($name) && trim($name) !== '' && mb_strlen($name) <= 300) $out[$id] = $name;
            }
            @file_put_contents($cacheFile, json_encode(['at' => microtime(true), 'labels' => $out], JSON_UNESCAPED_UNICODE));
            return $out;
        } catch (\Throwable) {
            self::songLabelTrace('resolver_exception', count($ids), $started);
        }
        return [];
    }

    /** Token interne du lab, lu depuis apps/ezs_lab/.env.local (mémoire uniquement). */
    private static function resolveLabToken(string $root): string
    {
        $path = $root . '/apps/ezs_lab/.env.local';
        if (!is_file($path) || !is_readable($path)) return '';
        $handle = @fopen($path, 'rb');
        if ($handle === false) return '';
        try {
            while (($line = fgets($handle, 16384)) !== false) {
                $line = trim($line);
                if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) continue;
                [$key, $value] = explode('=', $line, 2);
                if (trim($key) === 'EZSTUDIO_ANALYSIS_WORKER_TOKEN') {
                    $v = trim($value, " \t\n\r\0\x0B\"'");
                    return preg_match('/^[A-Za-z0-9_\-]{16,128}$/', $v) ? $v : '';
                }
            }
        } finally {
            fclose($handle);
        }
        return '';
    }

    /** Fixed diagnostic fields only; no payload, process output, paths or secrets. */
    private static function songLabelTrace(string $reason, int $requested, float $started, ?int $exitCode=null, ?int $resolved=null): void
    {
        if (PHP_OS_FAMILY !== 'Windows') return;
        $dir = rtrim(sys_get_temp_dir(), '/\\') . '/EZS_FIFO_UI_R1B';
        if (!is_dir($dir) && !@mkdir($dir, 0770, true) && !is_dir($dir)) return;
        $record = ['time'=>gmdate('c'),'reason'=>$reason,'requested'=>$requested,'resolved'=>$resolved,'exit_code'=>$exitCode,'elapsed_ms'=>(int)round((microtime(true)-$started)*1000)];
        $json = json_encode($record);
        if (is_string($json)) @file_put_contents($dir.'/song-labels.jsonl', $json."\n", FILE_APPEND|LOCK_EX);
    }

    /** @return array<int,string> */
    public static function read(): array
    {
        $lab = dirname(__DIR__, 4) . '/apps/ezs_lab';
        if (!is_file($lab.'/bin/console')) return [];
        try {
            $process = new Process([PHP_BINARY, 'bin/console', 'lab:queue:song-labels', '--no-interaction'], $lab);
            $process->setTimeout(5);
            $process->run();
            if (!$process->isSuccessful()) return [];
            return self::parse(trim($process->getOutput()));
        } catch (\Throwable) {
            // A title lookup failure cannot block FIFO observability or execution.
            return [];
        }
    }
}
