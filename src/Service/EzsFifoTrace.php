<?php

declare(strict_types=1);
namespace App\Service;

/**
 * Trace FIFO non intrusive (FIFO R1.0) : une ligne JSON par événement, append-only
 * avec verrou, aucun impact sur la logique (écriture supprimée silencieusement si
 * le répertoire n'est pas disponible). Les événements existants (admission,
 * réservation, exécution, clôture, retry, annulation) deviennent horodatés.
 */
final class EzsFifoTrace
{
    private static ?string $file = null;

    public static function log(string $event, array $fields = []): void
    {
        $file = self::$file ??= dirname(__DIR__, 2) . '/var/log/orchestrator/fifo_trace.jsonl';
        $line = json_encode(
            ['ts' => microtime(true), 'event' => $event] + $fields,
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
        if ($line === false) return;
        @file_put_contents($file, $line . "\n", FILE_APPEND | LOCK_EX);
    }
}
