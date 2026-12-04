<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\Database;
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
    public function __construct(private readonly Database $db) {}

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

        $root = dirname(__DIR__, 2);
        $python = (string) (getenv('EZSTUDIO_PROFILE_PYTHON') ?: ($_SERVER['EZSTUDIO_PROFILE_PYTHON'] ?? '') ?: 'H:/Python/pythoncore-3.14-64/python.exe');
        $script = $root . '/scripts/profile-mistral-local.py';
        $log = $root . '/var/log/profile-mistral-' . $song . '.log';
        @mkdir(dirname($log), 0777, true);
        $proc = proc_open(
            [$python, '-B', $script, '--database', $this->db->path(), '--song', (string) $song, '--run', (string) $run],
            [0 => ['file', 'NUL', 'r'], 1 => ['file', $log, 'a'], 2 => ['file', $log, 'a']],
            $pipes,
            $root,
            array_merge(getenv() ?: [], ['PYTHONUTF8' => '1', 'PYTHONIOENCODING' => 'utf-8'])
        );
        if (!is_resource($proc)) {
            return new JsonResponse(['ok' => false, 'error' => 'proc_open a échoué'], 500);
        }
        // Enregistrement dans l'ordonnanceur (analysis_jobs) : l'expertise locale y apparaît comme les autres jobs.
        $now = gmdate('Y-m-d\TH:i:s\Z');
        $this->db->pdo()->prepare(
            "INSERT INTO analysis_jobs(song_id, scientific_run_id, kind, status, progress, request_json, created_at, updated_at, dispatch_owner)
             VALUES(?,?, 'expertise', 'queued', 0, ?, ?, ?, 'lab')"
        )->execute([$song, $run, json_encode(['model' => 'mistral', 'source' => 'local'], JSON_UNESCAPED_UNICODE), $now, $now]);
        // Ne pas attendre : le fils continue en arrière-plan après la réponse.
        return new JsonResponse(['ok' => true, 'launching' => true, 'song' => $song, 'run' => $run, 'model' => 'mistral']);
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
