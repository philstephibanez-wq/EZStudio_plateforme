<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\Database;
use EZSLab\Service\LocalProfileQueue;
use EZSLab\Service\ProfileExpertisePrompt;
use EZSLab\Service\ProfileExpertiseStatus;
use App\Service\OrchestratorQueueClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Expertise profile par moteur LOCAL (ministral / llama-server).
 * Passe par la FIFO Orchestrator (analysis_jobs owner=orchestrator + dispatch) ;
 * le consommateur orchestrateur exécute le script lab. Ne touche pas au flux ChatGPT.
 */
final class ProfileMistralController
{
    public function __construct(
        private readonly Database $db,
        private readonly OrchestratorQueueClient $queue,
        private readonly ProfileExpertisePrompt $prompt,
        private readonly LocalProfileQueue $localQueue,
    ) {}

    #[Route('/profile/expertise-mistral', name: 'profile_expertise_mistral', methods: ['POST'])]
    public function launch(Request $request): JsonResponse
    {
        if ($request->headers->get('X-EZS-Expertise') !== 'mistral') {
            return new JsonResponse(['ok' => false, 'error' => 'header requis'], 403);
        }
        // Mode batch « Expertiser TOUT PROFILE » : dernier run PROFILE terminé par chanson.
        if ($request->request->get('all') === '1') {
            $rows = $this->db->pdo()->query(
                "SELECT s.id AS song_id, MAX(r.id) AS run_id FROM songs s
                 JOIN scientific_runs r ON r.song_id = s.id AND r.item = 'profile' AND r.state = 'done'
                 WHERE trim(s.title) <> '' AND trim(s.artist) <> ''
                 GROUP BY s.id ORDER BY s.title COLLATE NOCASE, s.artist COLLATE NOCASE, s.id"
            )->fetchAll(\PDO::FETCH_ASSOC);
            $queued = 0;
            $done = 0;
            $has = $this->db->pdo()->prepare(
                "SELECT 1 FROM profile_local_results WHERE song_id=? AND source_run_id=? AND model='mistral' AND state='done' LIMIT 1"
            );
            foreach ($rows as $c) {
                $songId = (int) $c['song_id'];
                $runId = (int) $c['run_id'];
                $has->execute([$songId, $runId]);
                if ($has->fetchColumn()) { $done++; continue; }
                $this->dispatchOne($songId, $runId);
                $queued++;
            }
            return new JsonResponse(['ok' => true, 'queued' => $queued, 'done' => $done, 'model' => 'mistral']);
        }

        $song = (int) $request->request->get('song', 0);
        $run = (int) $request->request->get('run', 0);
        $row = $this->db->pdo()->prepare('SELECT title, artist FROM songs WHERE id=?');
        $row->execute([$song]);
        $s = $row->fetch();
        if (!$s) {
            return new JsonResponse(['ok' => false, 'error' => 'chanson introuvable'], 404);
        }
        if (trim((string) $s['title']) === '' || trim((string) $s['artist']) === '') {
            return new JsonResponse(['ok' => false, 'error' => 'Titre et interprète requis.'], 422);
        }
        if ($run < 1) {
            return new JsonResponse(['ok' => false, 'error' => 'run requis'], 422);
        }
        $this->dispatchOne($song, $run);
        return new JsonResponse(['ok' => true, 'queued' => true, 'song' => $song, 'run' => $run, 'model' => 'mistral']);
    }

    /** Admission FIFO d'une expertise mistral (analysis_jobs owner=orchestrator + dispatch). */
    private function dispatchOne(int $song, int $run): void
    {
        $now = gmdate('Y-m-d\TH:i:s\Z');
        // Le chemin de la BDD lab est fourni par le lab lui-même dans le payload :
        // l'ordonnanceur reste agnostique et ne référence jamais la base lab (EZS-GATE-004).
        $activePrompt = $this->prompt->active();
        $payload = ['job' => 'profile_mistral', 'category' => 'Expertise', 'model' => 'mistral', 'song_id' => $song, 'run_id' => $run, 'ts' => time(),
            'prompt_revision_id' => (int) ($activePrompt['id'] ?? 0),
            'database' => dirname(__DIR__, 4) . '/data/databases/EZS_Lab.sqlite'];
        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO analysis_jobs(song_id, scientific_run_id, kind, status, progress, request_json, created_at, updated_at, dispatch_owner)
             VALUES(?,?, 'expertise', 'queued', 0, ?, ?, ?, 'orchestrator')"
        );
        $stmt->execute([$song, $run, json_encode($payload, JSON_UNESCAPED_UNICODE), $now, $now]);
        // analysis_job_id dans le payload : requis pour la relance FIFO (retry prepare).
        $payload['analysis_job_id'] = (int) $this->db->pdo()->lastInsertId();
        $this->db->pdo()->prepare("UPDATE analysis_jobs SET request_json=? WHERE id=?")
            ->execute([json_encode($payload, JSON_UNESCAPED_UNICODE), $payload['analysis_job_id']]);
        try {
            $this->queue->dispatch('lab', $payload);
        } catch (\Throwable $e) {
            $root = dirname(__DIR__, 2);
            @file_put_contents($root . '/var/log/profile-mistral-dispatch.log', gmdate('c') . ' ' . $e->getMessage() . "\n", FILE_APPEND);
        }
    }

    #[Route('/profile/expertise-mistral/status', name: 'profile_expertise_mistral_status', methods: ['GET'])]
    public function status(Request $request, ProfileExpertiseStatus $expertiseStatus): JsonResponse
    {
        $song = (int) $request->query->get('song', 0);
        $run = (int) $request->query->get('run', 0);
        if ($song < 1 || $run < 1) {
            return new JsonResponse(['ok' => false, 'error' => 'params invalides'], 400);
        }
        $s = $expertiseStatus->status($song, $run);
        $items = 0;
        $st = $this->db->pdo()->prepare(
            "SELECT jsonl, steps_json FROM profile_local_results WHERE song_id=? AND source_run_id=? AND model='mistral'"
        );
        $st->execute([$song, $run]);
        $row = $st->fetch(\PDO::FETCH_ASSOC) ?: ['jsonl' => '', 'steps_json' => '[]'];
        $jsonl = (string) ($row['jsonl'] ?? '');
        if ($jsonl !== '') {
            $items = substr_count($jsonl, "\n") + 1;
        }
        $steps = json_decode((string) ($row['steps_json'] ?? '[]'), true);
        $steps = is_array($steps) ? array_values($steps) : [];
        // Progression réelle déduite des étapes persistées (10 étapes prévues) ;
        // best-effort : pousse le % vers la FIFO orchestrateur pour la colonne Progression.
        if ($s['state'] === 'running' || $s['state'] === 'queued') {
            $done = count(array_filter($steps, static fn ($st) => ($st['status'] ?? '') === 'Terminé'));
            $pct = min(95, (int) round(100 * $done / 10));
            $s['progress'] = max((int) $s['progress'], $pct);
            try {
                $admitted = $this->localQueue->latestAdmittedJob($song);
                if ($admitted !== null) {
                    $this->queue->reportProgress((int) $admitted['global_job_id'], $s['state'] === 'running' ? max($pct, 5) : 0);
                }
            } catch (\Throwable) {
                // best-effort : ne jamais bloquer le statut
            }
        }
        return new JsonResponse([
            'state' => $s['state'],
            'progress' => $s['progress'],
            'attempts' => $s['attempts'],
            'live' => $s['live'],
            'model' => $s['model'],
            'preset' => $s['preset'],
            'seconds' => $s['seconds'],
            'items' => $items,
            'steps' => is_array($steps) ? array_values($steps) : [],
        ]);
    }
}
