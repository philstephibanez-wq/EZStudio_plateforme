<?php

declare(strict_types=1);

namespace App\Twig;

use App\Service\QueueBarrierPaths;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Expose l'état de la pause volontaire de la FIFO à Twig — placard d'alerte commun
 * à toutes les pages du lab. Lecture seule, partagée avec tous les noyaux (src/ + var/).
 */
final class QueuePauseExtension extends AbstractExtension
{
    /** @return array<string, mixed>|null */
    public function queueVoluntaryPause(): ?array
    {
        return QueueBarrierPaths::readVoluntaryPause();
    }

    /** Barrière KO (pause_on_error) : job bloquant en attente de « Relancer ». */
    public function queuePausedOnError(): ?array
    {
        $path = QueueBarrierPaths::pause(dirname(__DIR__, 2));
        if (!is_file($path)) {
            return null;
        }
        $raw = @file_get_contents($path);
        $pause = is_string($raw) ? json_decode($raw, true) : null;
        if (!is_array($pause) || ($pause['schema'] ?? null) !== 'ezs.queue.pause_on_ko.v1'
            || !is_int($pause['global_job_id'] ?? null) || $pause['global_job_id'] <= 0) {
            return ['schema' => 'ezs.queue.pause_on_ko.v1', 'invalid' => true, 'global_job_id' => 0];
        }
        return $pause;
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('queue_voluntary_pause', [$this, 'queueVoluntaryPause']),
            new TwigFunction('queue_paused_on_error', [$this, 'queuePausedOnError']),
        ];
    }
}
