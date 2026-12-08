<?php

declare(strict_types=1);

namespace EZSLab\Service;

use App\Service\OrchestratorQueueClient;

/**
 * Statut unifié de l'expertise mistral pour une chanson/run.
 *
 * Autorités, sans mélange : tant que le job tourne, l'état live vient de la FIFO
 * orchestrateur (OrchestratorQueueClient::profileExpertiseState) ; une fois le
 * résultat persisté (profile_local_results.state = done/invalid), il fait autorité.
 * Si l'orchestrateur est injoignable, on reste sur l'état local avec live=false
 * (jamais de fallback silencieux : le flag live dit explicitement la source).
 */
final class ProfileExpertiseStatus
{
    public function __construct(
        private readonly Database $db,
        private readonly OrchestratorQueueClient $queue,
        private readonly ProfileExpertisePrompt $prompt,
    ) {
    }

    /**
     * @return array{state: 'none'|'queued'|'running'|'done'|'invalid'|'ended_ko'|'cancelled', progress: int, attempts: int, live: bool, model: ?string, preset: ?string, seconds: ?float}
     */
    public function status(int $songId, int $runId, bool $live = true): array
    {
        $st = $this->db->pdo()->prepare(
            "SELECT model, preset, state, seconds, jsonl FROM profile_local_results WHERE song_id=? AND source_run_id=? AND model='mistral'"
        );
        $st->execute([$songId, $runId]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        $row = is_array($row) ? $row : null;

        $local = 'none';
        if ($row !== null) {
            $state = (string) $row['state'];
            $local = match (true) {
                $state === 'done' && (string) $row['jsonl'] !== '' => 'done',
                $state === 'invalid' => 'invalid',
                $state === 'running' => 'running',
                default => 'none',
            };
        }

        $base = [
            'model' => $row !== null ? (string) $row['model'] : null,
            'preset' => $row !== null ? (string) $row['preset'] : null,
            'seconds' => $row !== null && $row['seconds'] !== null ? (float) $row['seconds'] : null,
        ];

        $active = $this->prompt->active();
        $revision = (int) ($active['id'] ?? 0);
        $liveState = null;
        if ($live && $revision > 0) {
            try {
                $liveState = $this->queue->profileExpertiseState($songId, $runId, $revision);
            } catch (\Throwable) {
                $liveState = null;
            }
        }

        // Une nouvelle tentative en cours (FIFO) a priorité sur un résultat persisté :
        // sinon un re-run lancé après un 'done' n'afficherait jamais sa progression.
        if ($liveState !== null && in_array((string) $liveState['status'], ['progressing', 'waiting', 'cancelling'], true)) {
            return [
                'state' => ((string) $liveState['status'] === 'progressing') ? 'running' : 'queued',
                'progress' => (int) $liveState['progress'],
                'attempts' => (int) $liveState['attempts'],
                'live' => true,
            ] + $base;
        }

        // Résultat persisté terminé : autorité finale.
        if ($local === 'done' || $local === 'invalid') {
            return ['state' => $local, 'progress' => 100, 'attempts' => 0, 'live' => false] + $base;
        }

        if ($liveState !== null) {
            $state = match ((string) $liveState['status']) {
                'progressing' => 'running',
                'waiting', 'cancelling' => 'queued',
                'ended' => ($liveState['has_error'] === true || $local === 'none') ? 'ended_ko' : $local,
                'cancelled' => 'cancelled',
                default => 'queued',
            };
            return [
                'state' => $state,
                'progress' => (int) $liveState['progress'],
                'attempts' => (int) $liveState['attempts'],
                'live' => true,
            ] + $base;
        }

        return [
            'state' => $local,
            'progress' => $local === 'running' ? 50 : 0,
            'attempts' => 0,
            'live' => false,
        ] + $base;
    }
}
