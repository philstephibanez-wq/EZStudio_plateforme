<?php

declare(strict_types=1);

namespace App\Service;

use Shared\Runtime\Environment;

/** Production paths remain stable for offline operator tooling. */
final class QueueBarrierPaths
{
    public static function isTest(): bool
    {
        return Environment::isTest();
    }

    public static function pause(string $root): string
    {
        return rtrim($root, '/\\').'/var/orchestrator_queue_paused_on_error'.(self::isTest() ? '_test' : '').'.json';
    }

    public static function stoppedCancellation(string $root): string
    {
        return rtrim($root, '/\\').'/var/orchestrator_queue_stopped_cancel'.(self::isTest() ? '_test' : '').'.json';
    }

    /**
     * Pause VOLONTAIRE de la FIFO (bouton « Suspendre les jobs » ou arrêt ezs).
     * Persistante (survit à ezs stop/start) ; distincte de la barrière pause_on_ko.
     */
    public static function pauseVoluntary(string $root): string
    {
        return rtrim($root, '/\\').'/var/orchestrator_queue_paused_voluntary'.(self::isTest() ? '_test' : '').'.json';
    }

    /**
     * Lecture de la pause volontaire — utilisable par TOUTES les applis de la plateforme
     * (src/ et var/ sont partagés dans le monorepo) pour placarder un bandeau d'alerte.
     * Retourne null si aucune pause volontaire n'est active.
     */
    public static function readVoluntaryPause(?string $root = null): ?array
    {
        $root ??= dirname(__DIR__, 2);
        $path = self::pauseVoluntary($root);
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $pause = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($pause) || ($pause['schema'] ?? null) !== 'ezs.queue.pause_voluntary.v1') {
            return ['schema' => 'ezs.queue.pause_voluntary.v1', 'invalid' => true, 'paused_at' => null, 'reason' => 'barrier illisible', 'source' => null];
        }
        return $pause;
    }
}
