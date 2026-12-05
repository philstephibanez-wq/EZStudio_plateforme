<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\Database;
use App\Service\OrchestratorQueueClient;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Expertise profile par moteur LOCAL (ministral / llama-server).
 * Hors ordonnanceur : lancement direct en arrière-plan, résultat dans
 * profile_local_results. N'orchestre rien, ne touche pas au flux ChatGPT.
 */
final class ProfileMistralController
{
    public function __construct(private readonly Database $db, private readonly OrchestratorQueueClient $queue) {}

    #[Route('/workbench/profile/expertise-mistral', name: 'profile_expertise_mistral', methods: ['POST'])]
    public function launch(Request $request): JsonResponse
    {
        $song = (int) $request->request->get('song', 0);
        $run = (int) $request->request->get('run', 0);
        if ($request->headers->get('X-EZS-Expertise') !== 'mistral') {
            return new JsonResponse(['ok' => false, 'error' => 'header requis'], 403);
        }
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

        // L'expertise mistral passe par la FIFO Orchestrator : job analysis_jobs (owner=orchestrator)
        // + dispatch. Le consommateur orchestrateur exécute le script lab (type profile_mistral supporté).
        $now = gmdate('Y-m-d\TH:i:s\Z');
        // Le chemin de la BDD lab est fourni par le lab lui-même dans le payload :
        // l'ordonnanceur reste agnostique et ne référence jamais la base lab (EZS-GATE-004).
        $payload = ['job' => 'profile_mistral', 'category' => 'Expertise', 'model' => 'mistral', 'song_id' => $song, 'run_id' => $run, 'ts' => time(),
            'database' => dirname(__DIR__, 4) . '/data/databases/EZS_Lab.sqlite'];
        $this->db->pdo()->prepare(
            "INSERT INTO analysis_jobs(song_id, scientific_run_id, kind, status, progress, request_json, created_at, updated_at, dispatch_owner)
             VALUES(?,?, 'expertise', 'queued', 0, ?, ?, ?, 'orchestrator')"
        )->execute([$song, $run, json_encode($payload, JSON_UNESCAPED_UNICODE), $now, $now]);
        if ($this->queue !== null) {
            try {
                $this->queue->dispatch('lab', $payload);
            } catch (\Throwable $e) {
                $root = dirname(__DIR__, 2);
                @file_put_contents($root . '/var/log/profile-mistral-dispatch.log', gmdate('c') . ' ' . $e->getMessage() . "\n", FILE_APPEND);
            }
        }
        return new JsonResponse(['ok' => true, 'queued' => true, 'song' => $song, 'run' => $run, 'model' => 'mistral']);
    }

    #[Route('/workbench/profile/expertise-mistral/status', name: 'profile_expertise_mistral_status', methods: ['GET'])]
    public function status(Request $request): JsonResponse
    {
        $song = (int) $request->query->get('song', 0);
        $run = (int) $request->query->get('run', 0);
        $st = $this->db->pdo()->prepare(
            "SELECT model, preset, state, seconds, jsonl FROM profile_local_results WHERE song_id=? AND source_run_id=? AND model='mistral'"
        );
        $st->execute([$song, $run]);
        $row = $st->fetch();
        if (!$row) {
            return new JsonResponse(['state' => 'none']);
        }
        return new JsonResponse([
            'state' => $row['state'],
            'model' => $row['model'],
            'preset' => $row['preset'],
            'seconds' => $row['seconds'] === null ? null : (float) $row['seconds'],
            'items' => substr_count((string) $row['jsonl'], "\n") + ((string) $row['jsonl'] !== '' ? 1 : 0),
        ]);
    }
}
