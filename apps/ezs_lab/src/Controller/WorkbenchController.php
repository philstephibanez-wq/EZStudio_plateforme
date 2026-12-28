<?php

namespace EZSLab\Controller;

use EZSLab\Service\AnalysisRunRegistry;
use EZSLab\Service\CatalogService;
use EZSLab\Service\Database;
use EZSLab\Service\ProfileExecutionService;
use EZSLab\Service\WorkbenchCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class WorkbenchController extends AbstractController
{
    private const AUDIO_EXTENSIONS = ['wav','mp3','flac','ogg','oga','m4a','aac'];

    private function songId(Request $request): ?int
    {
        $value = filter_var(
            $request->query->get('song'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        return ($value === false || $value === null) ? null : (int)$value;
    }

    private function runId(Request $request): ?int
    {
        $value = filter_var(
            $request->query->get('run'),
            FILTER_VALIDATE_INT,
            ['options' => ['min_range' => 1]],
        );

        return ($value === false || $value === null) ? null : (int)$value;
    }

    /**
     * État combiné des alertes « file de traitement » (pause volontaire + barrière KO),
     * pour le polling du badge d'alerte dans l'entête. Lecture seule des barrières partagées.
     */
    #[Route('/api/queue/alert-state', name: 'lab_queue_alert_state', methods: ['GET'])]
    public function queueAlertState(): \Symfony\Component\HttpFoundation\JsonResponse
    {
        $root = $this->getParameter('kernel.project_dir');
        $koPath = \App\Service\QueueBarrierPaths::pause($root);
        $koRaw = is_file($koPath) ? @file_get_contents($koPath) : false;
        $ko = is_string($koRaw) ? json_decode($koRaw, true) : null;
        $ko = is_array($ko) && ($ko['schema'] ?? null) === 'ezs.queue.pause_on_ko.v1' && is_int($ko['global_job_id'] ?? null) && $ko['global_job_id'] > 0
            ? $ko : null;
        return $this->json([
            'ok' => true,
            'voluntary' => \App\Service\QueueBarrierPaths::readVoluntaryPause($root),
            'ko' => $ko,
        ], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/home', name: 'workbench_home', methods: ['GET'])]
    public function home(
        Request $request,
        CatalogService $catalog,
        \EZSLab\Service\LocalQueueVisibility $visibility,
        \EZSLab\Service\ProfileExpertiseJob $expertise,
        \EZSLab\Service\CoverService $coversSvc,
        \EZSLab\Service\ProfileComparisonService $comparisons,
        Database $database,
        \App\Service\OrchestratorQueueClient $queueClient,
    ): Response {
        $songs = $catalog->songs();
        // Tri / filtre alphabétique du catalogue (rendu 100% serveur, liens GET purs).
        [$songs, $sort, $letter] = self::applySort(
            $songs,
            (string) $request->query->get('sort', 'titre'),
            (string) $request->query->get('letter', '')
        );
        $queue = $visibility->snapshot($songs);
        $expertiseAvailable = true;
        $expertiseBlocked = [];
        try {
            $expertiseStates = $expertise->catalogueQueueStates();
            // Blocage métadonnées : chansons avec run PROFILE terminé mais titre/interprète vide.
            $expertiseBlocked = $expertise->blockedCandidates();
        } catch (\Throwable) {
            $expertiseAvailable = false;
            $expertiseStates = [];
        }
        // Pochettes (covers) : map song_id => extension, pour les chansons dont le MP3
        // embarque une pochette (ou déjà extraite en cache).
        $covers = [];
        foreach ($songs as $song) {
            $hash = (string) ($song['audio_sha256'] ?? '');
            if ($hash === '') {
                continue;
            }
            $info = $coversSvc->coverInfo($hash);
            if ($info !== null) {
                $covers[(int) $song['id']] = $info;
            }
        }
        // Alertes rapprochement : chansons dont la dernière comparaison persistée contient ≥1 « faux ».
        try {
            $comparisonFaux = $comparisons->latestFauxCounts($database);
            $comparisonMissing = $comparisons->missingRapprochements($database);
        } catch (\Throwable) {
            $comparisonFaux = [];
            $comparisonMissing = [];
        }
        // Statut de rapprochement par chanson : 'done' | 'running' | 'queued' | 'none'.
        try {
            $songIds = array_map(static fn (array $s): int => (int) $s['id'], $songs);
            $queueStates = $queueClient->rapprochementStates($songIds);
            $rapprochementStates = $comparisons->catalogueRapprochementStates($database, $queueStates);
        } catch (\Throwable) {
            $rapprochementStates = [];
        }
        // Snapshot FIFO UNIQUE (orchestrator /api/v2/queue/snapshot) : état de chaque job
        // mappé via App\Queue\JobStateBadge (waiting/running/done/ko/cancelled).
        // job_states[song_id][phase] = ['key'=>..,'label'=>..,'class'=>..,'title'=>..]
        $jobStates = [];
        try {
            $snap = $queueClient->snapshot();
            foreach ($snap['jobs'] as $job) {
                $songId = $job['song_id'] ?? null;
                $phase = self::phaseOfType((string) ($job['type'] ?? ''));
                if ($songId === null || $phase === null) { continue; }
                $state = is_array($job['state'] ?? null) ? $job['state'] : \App\Queue\JobStateBadge::mapRow(['status' => $job['status'] ?? '', 'has_error' => !empty($job['has_error'])]);
                $prev = $jobStates[(int) $songId][$phase] ?? null;
                // Priorité d'affichage : en cours > en attente > KO > fait > annulé
                $rank = ['running' => 4, 'waiting' => 3, 'ko' => 2, 'done' => 1, 'cancelled' => 0, 'unknown' => 0];
                if ($prev === null || ($rank[$state['key']] ?? 0) >= ($rank[$prev['key']] ?? 0)) {
                    $jobStates[(int) $songId][$phase] = $state;
                }
            }
        } catch (\Throwable) {
            $jobStates = [];
        }
        return $this->render('profile/home.html.twig', [
            'job_states' => $jobStates,
            'songs' => $songs,
            'queue_active' => $queue['active'],
            'comparison_faux' => $comparisonFaux,
            'comparison_missing' => $comparisonMissing,
            'rapprochement_states' => $rapprochementStates,
            'expertise_available' => $expertiseAvailable,
            'expertise_states' => $expertiseStates,
            'expertise_blocked' => $expertiseBlocked,
            'covers' => $covers,
            'sort' => $sort,
            'letter' => $letter,
            'letters' => range('A', 'Z'),
        ]);
    }

    /** Colonne du catalogue pour un type de job FIFO (profile* -> profile, etc.). */
    private static function phaseOfType(string $type): ?string
    {
        return match (strtolower($type)) {
            'profile', 'profile_gemini', 'profile_mistral', 'profile_chatgpt' => 'profile',
            'stems' => 'stems',
            'chords' => 'chords',
            'lyrics' => 'lyrics',
            default => null,
        };
    }

    /** Première lettre A-Z du champ (accents ramenés à la lettre de base). */
    private static function firstLetter(string $s): string
    {
        $s = trim($s);
        if ($s === '') {
            return '';
        }
        $map = ['À'=>'A','Â'=>'A','Ä'=>'A','É'=>'E','È'=>'E','Ê'=>'E','Ë'=>'E','Î'=>'I','Ï'=>'I','Ô'=>'O','Ö'=>'O','Ù'=>'U','Û'=>'U','Ü'=>'U','Ç'=>'C','Ñ'=>'N','Ý'=>'Y','Æ'=>'A','Œ'=>'O'];
        $c = mb_strtoupper(mb_substr($s, 0, 1));
        $t = $map[$c] ?? strtoupper((string) iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $c));
        return preg_match('/^[A-Z]$/', $t) ? $t : '';
    }

    /**
     * Tri + filtre alphabétique du catalogue, 100% serveur.
     * @return array{0: list<array>, 1: string, 2: string} songs triés/filtrés, sort retenu, lettre retenue
     */
    public static function applySort(array $songs, string $sort, string $letter): array
    {
        if (!in_array($sort, ['titre', 'interprete'], true)) {
            $sort = 'titre';
        }
        $letter = strtoupper(substr($letter, 0, 1));
        if (!preg_match('/^[A-Z]$/', $letter)) {
            $letter = '';
        }
        if ($letter !== '') {
            $songs = array_values(array_filter($songs, static function (array $s) use ($sort, $letter): bool {
                $field = $sort === 'interprete' ? (string) ($s['artist'] ?? '') : (string) ($s['title'] ?? '');
                return self::firstLetter($field) === $letter;
            }));
        }
        usort($songs, static function (array $a, array $b) use ($sort): int {
            $fa = $sort === 'interprete' ? (string) ($a['artist'] ?? '') : (string) ($a['title'] ?? '');
            $fb = $sort === 'interprete' ? (string) ($b['artist'] ?? '') : (string) ($b['title'] ?? '');
            return strcasecmp($fa, $fb);
        });
        return [$songs, $sort, $letter];
    }

    #[Route('/analyze-all', name: 'profile_analyze_all', methods: ['POST'])]
    public function analyzeAllProfiles(Request $request, \EZSLab\Service\LocalProfileQueue $queue, WorkbenchCatalog $catalog): Response
    {
        $site = (string)$request->headers->get('Sec-Fetch-Site','');
        $origin = (string)$request->headers->get('Origin','');
        $referer = (string)$request->headers->get('Referer','');
        $base = $request->getSchemeAndHttpHost();
        if (($site !== '' && $site !== 'same-origin') || ($origin !== '' && $origin !== $base)
            || ($site === '' && $origin === '' && !str_starts_with($referer,$base.'/'))) {
            return new Response('Origine du formulaire refusée.',403);
        }
        $queued = 0; $skippedActive = 0; $skippedMissingSource = 0;
        foreach ($catalog->songs() as $song) {
            try {
                $result = $queue->enqueue((int)$song['id']);
                if ($result['created']) ++$queued;
                else ++$skippedActive;
            } catch (\DomainException) {
                ++$skippedMissingSource;
            }
        }
        return new RedirectResponse($this->generateUrl('workbench_home', [
            'profile_all_queued'=>$queued,
            'profile_all_skipped_active'=>$skippedActive,
            'profile_all_skipped_source'=>$skippedMissingSource,
        ]));
    }

    #[Route('/export-all.zip', name: 'profile_export_all_zip', methods: ['GET'])]
    public function exportAllProfilesZip(): Response
    {
        $projectDir = dirname(__DIR__, 2);
        $script = $projectDir
            .DIRECTORY_SEPARATOR.'scripts'
            .DIRECTORY_SEPARATOR.'export-profile-results.py';

        if (!is_file($script)) {
            return new Response('profile_exporter_missing', 500);
        }

        $python = trim((string)(
            getenv('BENCH_PYTHON')
            ?: 'H:\\Python\\pythoncore-3.14-64\\python.exe'
        ));
        if ($python === '' || !is_file($python)) {
            return new Response('profile_export_python_missing', 500);
        }

        $tempRoot = is_dir('H:\\temp') ? 'H:\\temp' : sys_get_temp_dir();
        $output = $tempRoot
            .DIRECTORY_SEPARATOR
            .'EZStudio_PROFILE_ALL_'
            .gmdate('Ymd_His')
            .'_'.bin2hex(random_bytes(3))
            .'.zip';

        $command = escapeshellarg($python)
            .' '.escapeshellarg($script)
            .' --repo '.escapeshellarg($projectDir)
            .' --output '.escapeshellarg($output)
            .' 2>&1';

        $lines = [];
        $exitCode = 0;
        exec($command, $lines, $exitCode);

        if ($exitCode !== 0 || !is_file($output)) {
            return new Response(
                "profile_export_failed\n".implode("\n", $lines),
                500,
                ['Content-Type' => 'text/plain; charset=UTF-8']
            );
        }

        $response = $this->file($output, basename($output));
        // Explicit ZIP MIME avoids Symfony File::getMimeType(), which requires
        // the optional symfony/mime component.
        $response->headers->set('Content-Type', 'application/zip');
        $response->deleteFileAfterSend(true);
        return $response;
    }

    #[Route('/analysis/jobs/{id<\d+>}/cancel', name: 'analysis_job_cancel', methods: ['POST'])]
    public function cancelAnalysisJob(
        int $id,
        Request $request,
        Database $db,
        \EZSLab\Service\LocalProfileQueue $queue,
    ): Response {
        try {
            $current = $db->analysisJob($id);
            if ($current === null) throw new \DomainException('job_not_found');
            if ((string)($current['dispatch_owner'] ?? 'lab') === 'orchestrator') {
                throw new \DomainException('archived_global_job_read_only');
            }
            $job = $db->requestAnalysisJobCancellation($id);
            $queue->cancelInOrchestrator($job);
            if ((string)($job['status'] ?? '') === 'cancelled'
                && in_array((string)($job['kind'] ?? ''), ['profile','assistant.profile.review'], true)) {
            }
        } catch (\DomainException|\RuntimeException $e) {
            $code = preg_match('/^[a-z0-9_]+$/D',$e->getMessage()) ? $e->getMessage() : 'job_cancellation_refused';
            return $request->isXmlHttpRequest()
                ? $this->json(['error'=>$code],409)
                : new Response($code,409);
        }

        if ($request->isXmlHttpRequest()) {
            return $this->json([
                'job_id' => (int)($job['id'] ?? $id),
                'status' => (string)($job['status'] ?? ''),
                'progress' => (int)($job['progress'] ?? 0),
            ]);
        }

        return new RedirectResponse($this->generateUrl('workbench_home'));
    }

    #[Route('/import', name: 'workbench_import', methods: ['GET'])]
    public function import(Request $request, WorkbenchCatalog $catalog, Database $database): Response
    {
        // Empreinte affichée UNIQUEMENT si une chanson est explicitement sélectionnée
        // (?song=... ) : la page d'import sans sélection ne montre rien.
        $explicitSong = $request->query->has('song') ? $this->songId($request) : null;
        $selected = $catalog->selectedSong($this->songId($request));
        $fingerprint = null;
        if ($selected !== null && $explicitSong !== null) {
            $st = $database->pdo()->prepare('SELECT audio_sha256, audio_fingerprint FROM songs WHERE id=?');
            $st->execute([(int) $selected['id']]);
            $row = $st->fetch(\PDO::FETCH_ASSOC);
            if (is_array($row)) {
                $fingerprint = ['sha256' => (string) $row['audio_sha256'], 'acoustid' => $row['audio_fingerprint'] ?: null];
            }
        }
        return $this->render('profile/import.html.twig', [
            'songs' => $catalog->songs(),
            'selected_song' => $selected,
            'fingerprint' => $fingerprint,
        ]);
    }

    #[Route('/stems-legacy', name: 'workbench_stems', methods: ['GET'])]
    public function stems(
        Request $request,
        WorkbenchCatalog $catalog,
        AnalysisRunRegistry $runRegistry,
    ): Response {
        $song = $catalog->selectedSong($this->songId($request));
        $runs = [];
        $selectedRun = null;

        if ($song) {
            $seen = [];
            foreach ($song['song_ids'] ?? [(int)$song['id']] as $songId) {
                foreach ($runRegistry->runsForSongItem((int)$songId, 'stems') as $row) {
                    $id = (int)$row['id'];
                    if (isset($seen[$id])) {
                        continue;
                    }
                    $seen[$id] = true;
                    $full = $runRegistry->run($id);
                    if ($full) {
                        $full['audio_artifacts'] = $this->audioArtifacts(
                            $full['artifacts'] ?? []
                        );
                        $runs[] = $full;
                    }
                }
            }

            usort(
                $runs,
                static fn(array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']
            );

            $requestedRunId = $this->runId($request);
            foreach ($runs as $candidate) {
                if ($requestedRunId !== null && (int)$candidate['id'] === $requestedRunId) {
                    $selectedRun = $candidate;
                    break;
                }
            }

            if ($selectedRun === null) {
                foreach ($runs as $candidate) {
                    if (
                        (string)$candidate['state'] === 'done'
                        && ($candidate['audio_artifacts'] ?? []) !== []
                    ) {
                        $selectedRun = $candidate;
                        break;
                    }
                }
            }

            if ($selectedRun === null && $runs !== []) {
                $selectedRun = $runs[0];
            }
        }

        return $this->render('profile/stems.html.twig', [
            'songs' => $catalog->songs(),
            'selected_song' => $song,
            'latest_run' => $catalog->latestRun($song),
            'stems_runs' => $runs,
            'selected_stems_run' => $selectedRun,
        ]);
    }

    #[Route('/chords', name: 'workbench_chords', methods: ['GET'])]
    public function chords(Request $request, WorkbenchCatalog $catalog): Response
    {
        $song = $catalog->selectedSong($this->songId($request));
        $run = $catalog->latestChordsRun($song);

        if ($run === null) {
            return $this->render('profile/no_chords.html.twig', [
                'songs' => $catalog->songs(),
                'selected_song' => $song,
            ]);
        }

        return new RedirectResponse(
            $this->generateUrl('bench_view', ['id' => (int)$run['id']])
        );
    }

    #[Route('/lyrics', name: 'workbench_lyrics', methods: ['GET'])]
    public function lyrics(Request $request, WorkbenchCatalog $catalog): Response
    {
        $song = $catalog->selectedSong($this->songId($request));

        return $this->render('profile/lyrics.html.twig', [
            'songs' => $catalog->songs(),
            'selected_song' => $song,
            'latest_run' => $catalog->latestRun($song),
        ]);
    }

    #[Route('/runs', name: 'workbench_runs', methods: ['GET'])]
    public function runs(Request $request, WorkbenchCatalog $catalog): Response
    {
        $song = $catalog->selectedSong($this->songId($request));

        return $this->render('profile/runs.html.twig', [
            'songs' => $catalog->songs(),
            'selected_song' => $song,
            'runs' => $song['runs'] ?? [],
        ]);
    }

    private function audioArtifacts(array $artifacts): array
    {
        $out = [];

        foreach ($artifacts as $artifact) {
            $path = trim((string)($artifact['path'] ?? ''));
            $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));
            if ($path === '' || !in_array($ext, self::AUDIO_EXTENSIONS, true)) {
                continue;
            }

            $metadata = json_decode((string)($artifact['metadata_json'] ?? ''), true);
            if (!is_array($metadata)) {
                $metadata = [];
            }

            $role = (string)($artifact['role'] ?? 'audio');
            $artifact['metadata'] = $metadata;
            $artifact['group'] = $this->artifactGroup($role, $metadata);
            $artifact['harmonic_default'] = $this->harmonicDefault($role, $metadata);
            $artifact['display_label'] = $this->displayLabel($role, $metadata);
            $artifact['confidence'] = $this->confidence($metadata);

            $out[] = $artifact;
        }

        usort($out, static function(array $a, array $b): int {
            $groups = ['vocals'=>0,'rhythm'=>1,'bass'=>2,'guitar'=>3,'keys'=>4,'strings'=>5,'winds'=>6,'plucked'=>7,'other'=>8];
            $ga = $groups[(string)$a['group']] ?? 99;
            $gb = $groups[(string)$b['group']] ?? 99;
            return $ga <=> $gb ?: strcasecmp((string)$a['display_label'], (string)$b['display_label']);
        });

        return $out;
    }

    private function artifactGroup(string $role, array $metadata): string
    {
        $taxonomy = strtolower((string)($metadata['taxonomy_group'] ?? ''));
        if ($taxonomy !== '') {
            return $taxonomy;
        }

        $r = strtolower($role);
        if (str_contains($r, 'vocal') || str_contains($r, 'voice')) return 'vocals';
        if (str_contains($r, 'drum') || str_contains($r, 'kick') || str_contains($r, 'snare')
            || str_contains($r, 'cymbal') || str_contains($r, 'percussion') || str_contains($r, 'hi_hat')) return 'rhythm';
        if (str_contains($r, 'bass') || str_contains($r, 'contrabass')) return 'bass';
        if (str_contains($r, 'guitar')) return 'guitar';
        if (str_contains($r, 'piano') || str_contains($r, 'organ') || str_contains($r, 'synth')
            || str_contains($r, 'keys')) return 'keys';
        if (str_contains($r, 'violin') || str_contains($r, 'viola') || str_contains($r, 'cello')
            || str_contains($r, 'string')) return 'strings';
        if (str_contains($r, 'flute') || str_contains($r, 'sax') || str_contains($r, 'brass')
            || str_contains($r, 'reed') || str_contains($r, 'wind')) return 'winds';
        if (str_contains($r, 'banjo') || str_contains($r, 'mandolin') || str_contains($r, 'ukulele')
            || str_contains($r, 'harp') || str_contains($r, 'pluck')) return 'plucked';
        return 'other';
    }

    private function harmonicDefault(string $role, array $metadata): bool
    {
        if (array_key_exists('harmonic_default', $metadata)) {
            return (bool)$metadata['harmonic_default'];
        }

        return in_array(
            $this->artifactGroup($role, $metadata),
            ['bass','guitar','keys','strings','winds','plucked','other'],
            true
        );
    }

    private function displayLabel(string $role, array $metadata): string
    {
        foreach (['instrument_label','taxonomy_label','display_label'] as $key) {
            $value = trim((string)($metadata[$key] ?? ''));
            if ($value !== '') {
                return $value;
            }
        }

        return ucwords(str_replace(['_','-'], ' ', $role));
    }

    private function confidence(array $metadata): ?float
    {
        foreach (['instrument_confidence','classifier_confidence','confidence'] as $key) {
            if (isset($metadata[$key]) && is_numeric($metadata[$key])) {
                return max(0.0, min(1.0, (float)$metadata[$key]));
            }
        }
        return null;
    }
}
