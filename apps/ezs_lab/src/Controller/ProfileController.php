<?php

namespace EZSLab\Controller;

use EZSLab\Service\AnalysisRunRegistry;
use EZSLab\Service\ProfileExecutionService;
use EZSLab\Service\ProfileFrenchSummary;
use EZSLab\Service\ProfileItemsView;
use EZSLab\Service\ProfileValidationService;
use EZSLab\Service\WorkbenchCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Process\Process;
use Symfony\Component\Routing\Attribute\Route;

final class ProfileController extends AbstractController
{
    /** Un job d'analyse est actif s'il est queued/running côté lab (pas les états de runs, qui peuvent être zombie). */
    private function analysisJobActive(\EZSLab\Service\Database $db, array $songIds): bool
    {
        $ids = array_values(array_filter(array_map('intval', $songIds)));
        if ($ids === []) return false;
        $stmt = $db->pdo()->prepare(
            'SELECT COUNT(*) FROM analysis_jobs WHERE song_id IN (' . implode(',', array_fill(0, count($ids), '?')) . ") AND status IN ('queued','running','created','progressing')"
        );
        $stmt->execute($ids);
        return (int) $stmt->fetchColumn() > 0;
    }

    /** JSONL d'analyse du run terminé (export Python, mis en cache par finished_at comme la vue items). */
    private function analysisJsonlFor(?array $run): ?string
    {
        if (!$run || ($run['state'] ?? null) !== 'done') return null;
        $root = dirname(__DIR__, 2);
        $cacheFile = $root . '/var/cache/ezs_lab/profile_jsonl_' . (int) $run['id'] . '.json';
        $stamp = (string) ($run['finished_at'] ?? $run['created_at'] ?? '');
        if (is_file($cacheFile)) {
            $cached = json_decode((string) @file_get_contents($cacheFile), true);
            if (is_array($cached) && ($cached['updated_at'] ?? null) === $stamp && is_string($cached['jsonl'] ?? null)) {
                return $cached['jsonl'];
            }
        }
        $python = (string) (getenv('EZSTUDIO_PROFILE_PYTHON') ?: ($_SERVER['EZSTUDIO_PROFILE_PYTHON'] ?? '') ?: (getenv('EZS_PYTHON_BIN') ?: '') ?: 'python');
        $process = new Process(
            [$python, '-B', $root . '/scripts/export-profile-analysis-jsonl.py', '--database', dirname(__DIR__, 4) . '/data/databases/EZS_Lab.sqlite', '--run-id', (string) (int) $run['id']],
            $root,
            ['PYTHONUTF8' => '1', 'PYTHONIOENCODING' => 'utf-8']
        );
        $process->setTimeout(15);
        try {
            $process->mustRun();
            $jsonl = $process->getOutput();
        } catch (\Throwable) {
            return null;
        }
        @file_put_contents($cacheFile, json_encode(['updated_at' => $stamp, 'jsonl' => $jsonl], JSON_UNESCAPED_UNICODE));
        return $jsonl;
    }

    private function songId(Request $request): ?int
    {
        $value = filter_var($request->query->get('song'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        return ($value === false || $value === null) ? null : (int)$value;
    }

    /**
     * L'expertise unique du song/run : la plus récente produite, quel que soit le moteur
     * (mistral/ministral local ou Gemini). Aucune priorité entre moteurs — on teste
     * un moteur à la fois, le rapprochement compare CETTE expertise à l'analyse.
     * @return array{model: string, jsonl: string}|null
     */
    private function expertiseFor(\EZSLab\Service\Database $db, ?array $song, ?array $run): ?array
    {
        if (!$song || !$run || ($run['state'] ?? null) !== 'done') {
            return null;
        }
        $songIds = $song['song_ids'] ?? [(int) $song['id']];
        $placeholders = implode(',', array_map('intval', $songIds));
        $runId = (int) $run['id'];
        $candidates = [];
        $st = $db->pdo()->prepare(
            "SELECT model, jsonl, created_at FROM profile_local_results
             WHERE song_id IN ($placeholders) AND source_run_id=? AND state='done' AND jsonl<>''
             ORDER BY created_at DESC LIMIT 1"
        );
        $st->execute([$runId]);
        if ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
            $candidates[] = ['model' => (string) $row['model'], 'jsonl' => (string) $row['jsonl'], 'at' => (string) $row['created_at']];
        }
        $st = $db->pdo()->prepare(
            "SELECT 'gemini' AS model, c.jsonl, r.created_at FROM profile_gemini_results c
             JOIN profile_expertise_prompt_revision r ON r.id = c.prompt_revision_id
             WHERE c.song_id IN ($placeholders) AND c.source_run_id=? AND c.jsonl<>''
             ORDER BY r.created_at DESC LIMIT 1"
        );
        $st->execute([$runId]);
        if ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
            $candidates[] = ['model' => 'gemini', 'jsonl' => (string) $row['jsonl'], 'at' => (string) $row['created_at']];
        }
        // Analyse et expertise sont strictement indépendantes : si le run sélectionné
        // n'a pas d'expertise persistée, on affiche la dernière expertise de la chanson
        // (tout run), marquée comme telle (fallback_run).
        if (!$candidates) {
            $st = $db->pdo()->prepare(
                "SELECT 'gemini' AS model, c.jsonl, r.created_at, c.source_run_id AS fb_run
                 FROM profile_gemini_results c
                 JOIN profile_expertise_prompt_revision r ON r.id = c.prompt_revision_id
                 WHERE c.song_id IN ($placeholders) AND c.jsonl<>''
                 ORDER BY r.created_at DESC LIMIT 1"
            );
            $st->execute();
            if ($row = $st->fetch(\PDO::FETCH_ASSOC)) {
                $candidates[] = ['model' => 'gemini', 'jsonl' => (string) $row['jsonl'],
                    'at' => (string) $row['created_at'], 'fallback_run' => (int) $row['fb_run']];
            }
        }
        if (!$candidates) {
            return null;
        }
        usort($candidates, static fn($a, $b) => strcmp($b['at'], $a['at']));
        $best = $candidates[0];
        return ['model' => $best['model'], 'jsonl' => $best['jsonl'], 'fallback_run' => $best['fallback_run'] ?? null];
    }

    /** Expertise affichée server-side : items du JSONL de l'expertise unique (voir expertiseFor). */
    private function expertiseItemsFor(\EZSLab\Service\Database $db, ?array $song, ?array $run): ?array
    {
        $exp = $this->expertiseFor($db, $song, $run);
        if (!$exp) {
            return null;
        }
        $jsonl = $exp['jsonl'];
        $items = [];
        foreach (preg_split('/\r?\n/', trim((string) $jsonl)) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '{')) continue;
            $o = json_decode($line, true);
            if (is_array($o) && isset($o['item_id'])) {
                // Agnosticisme : aucun statut documentaire dérivé du texte du modèle.
                // Le commentaire est conservé tel quel (donnée brute) ; le statut
                // documentaire relève exclusivement de la validation humaine.
                // (Le domaine n'intervient que dans le rapprochement, pas dans l'expertise.)
                if (isset($o['sources']) && is_array($o['sources'])) {
                    $o['sources'] = array_map(static function ($u) {
                        $u = (string) $u;
                        $host = parse_url($u, PHP_URL_HOST);
                        return ['u' => $u, 'h' => $host ?: $u];
                    }, $o['sources']);
                }
                $items[(string) $o['item_id']] = $o;
            }
        }
        return $items ?: null;
    }

    /** Affichage : lecture seule du rapprochement persisté en BDD (jamais de calcul à l'affichage). */
    private function comparisonFor(\EZSLab\Service\Database $db, \EZSLab\Service\ProfileComparisonService $comparison, ?array $song, ?array $run): ?array
    {
        if (!$song || !$run || ($run['state'] ?? null) !== 'done') {
            return null;
        }
        $songIds = $song['song_ids'] ?? [(int) $song['id']];
        $st = $db->pdo()->prepare(
            "SELECT verdicts_json FROM profile_comparisons WHERE song_id IN (" . implode(',', array_map('intval', $songIds)) . ") AND source_run_id=? ORDER BY created_at DESC LIMIT 1"
        );
        $st->execute([(int) $run['id']]);
        $cached = $st->fetchColumn();
        if (is_string($cached) && $cached !== '') {
            $d = json_decode($cached, true);
            if (is_array($d)) {
                return $d;
            }
        }
        return null;
    }

    /** Bouton « Rapprocher » : délègue au service (même code que le déclenchement automatique post-expertise). */
    private function computeAndPersistComparison(\EZSLab\Service\Database $db, \EZSLab\Service\ProfileComparisonService $comparison, int $songId, int $runId): void
    {
        $comparison->computeAndPersist($db, $songId, $runId);
    }
    /** Dernier résultat d'expertise mistral (local) pour la chanson/run sélectionné. */
    private function latestMistralResult(\EZSLab\Service\Database $db, ?array $song, ?array $run): ?array
    {
        if (!$song || !$run) {
            return null;
        }
        $songIds = $song['song_ids'] ?? [(int) $song['id']];
        $st = $db->pdo()->prepare(
            "SELECT model, preset, state, seconds, jsonl, created_at FROM profile_local_results
             WHERE song_id IN (" . implode(',', array_map('intval', $songIds)) . ") AND source_run_id=? AND model='mistral'
             AND state='done' AND jsonl<>''
             ORDER BY created_at DESC LIMIT 1"
        );
        $st->execute([(int) $run['id']]);
        $row = $st->fetch();
        if (!$row) {
            $st = $db->pdo()->prepare(
                "SELECT model, preset, state, seconds, jsonl, created_at FROM profile_local_results
                 WHERE song_id IN (" . implode(',', array_map('intval', $songIds)) . ") AND model='mistral'
                 AND state='done' AND jsonl<>'' ORDER BY created_at DESC LIMIT 1"
            );
            $st->execute();
            $row = $st->fetch();
        }
        return $row ?: null;
    }

    /** Pipeline de l'expertise (étapes persistées par le runner local) + métadonnées preset/prompt. */
    private function expertisePipelineFor(\EZSLab\Service\Database $db, ?array $song, ?array $run): ?array
    {
        if (!$song || !$run) {
            return null;
        }
        $songIds = $song['song_ids'] ?? [(int) $song['id']];
        $st = $db->pdo()->prepare(
            "SELECT model, preset, state, seconds, steps_json, prompt_revision_id, created_at FROM profile_local_results
             WHERE song_id IN (" . implode(',', array_map('intval', $songIds)) . ") AND source_run_id=? AND state IN ('done','running','invalid')
             ORDER BY created_at DESC LIMIT 1"
        );
        $st->execute([(int) $run['id']]);
        $row = $st->fetch(\PDO::FETCH_ASSOC);
        if (!$row) {
            $st = $db->pdo()->prepare(
                "SELECT model, preset, state, seconds, steps_json, prompt_revision_id, created_at FROM profile_local_results
                 WHERE song_id IN (" . implode(',', array_map('intval', $songIds)) . ") AND state IN ('done','running','invalid')
                 ORDER BY created_at DESC LIMIT 1"
            );
            $st->execute();
            $row = $st->fetch(\PDO::FETCH_ASSOC);
        }
        if (!$row) {
            return null;
        }
        $steps = json_decode((string) ($row['steps_json'] ?? '[]'), true);
        return [
            'model' => (string) $row['model'],
            'preset' => (string) $row['preset'],
            'state' => (string) $row['state'],
            'seconds' => $row['seconds'],
            'prompt_revision_id' => $row['prompt_revision_id'] !== null ? (int) $row['prompt_revision_id'] : null,
            'created_at' => (string) $row['created_at'],
            'steps' => is_array($steps) ? $steps : [],
        ];
    }

    #[Route('/profile', name: 'workbench_profile', methods: ['GET'])]
    public function index(
        Request $request,
        WorkbenchCatalog $catalog,
        AnalysisRunRegistry $runRegistry,
        ProfileExecutionService $execution,
        ProfileFrenchSummary $summary,
        ProfileValidationService $validation,
        ProfileItemsView $itemsView,
        \EZSLab\Service\ProfileExpertisePrompt $expertisePrompt,
        \EZSLab\Service\Database $db,
        \EZSLab\Service\ProfileComparisonService $comparison,
        \EZSLab\Service\ProfileExpertiseStatus $expertiseStatus,
        \EZSLab\Service\CoverService $covers,
    ): Response {
        $song = $catalog->selectedSong($this->songId($request));
        $runs = [];
        $selected = null;

        if ($song) {
            $seen = [];
            // Une requête groupée pour tous les song_ids du groupe (évite le N+1).
            $allSongIds = array_map('intval', $song['song_ids'] ?? [(int)$song['id']]);
            foreach ($runRegistry->runsForSongsItem($allSongIds, 'profile') as $row) {
                $id = (int)$row['id'];
                if (isset($seen[$id])) continue;
                $seen[$id] = true;
                $full = $runRegistry->run($id);
                if ($full) $runs[] = $full;
            }
            usort($runs, static fn(array $a, array $b): int => (int)$b['id'] <=> (int)$a['id']);

            $requested = filter_var($request->query->get('run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
            if ($requested !== false && $requested !== null) {
                foreach ($runs as $candidate) {
                    if ((int)$candidate['id'] === (int)$requested) {
                        $selected = $candidate;
                        break;
                    }
                }
            }
        }

        if ($selected === null && $runs !== []) {
            // Prefer an in-progress run (a freshly launched analysis makes the
            // displayed expertise/comparison obsolete until it reaches done),
            // then the newest completed result, never a cancelled attempt.
            if ($selected === null) {
                // Un run en cours est prioritaire sur un ancien run terminé.
                foreach ($runs as $candidate) {
                    // Seul un run réellement EN COURS est prioritaire ; un run
                    // "queued" n'a encore rien produit (0 moteurs) et ne doit pas
                    // masquer l'affichage historique du dernier run terminé.
                    if (in_array($candidate['state'] ?? '', ['running', 'cancelling'], true)) {
                        $selected = $candidate;
                        break;
                    }
                }
            }
            if ($selected === null) {
                foreach ($runs as $candidate) {
                    if (($candidate['state'] ?? null) === 'done') {
                        $selected = $candidate;
                        break;
                    }
                }
            }
            $selected ??= $runs[0];
        }

        $liveModules = [];
        if ($selected !== null && ($selected['state'] ?? '') !== 'done') {
            $labels = $selected['labels'] ?? [];
            if (is_string($labels)) $labels = json_decode($labels, true) ?: [];
            $jobId = (int) ($labels['analysis_job_id'] ?? 0);
            if ($jobId > 0) {
                $livePath = dirname(__DIR__, 2) . '/var/tmp/jobs/' . $jobId . '/modules-live.json';
                if (is_file($livePath) && filesize($livePath) > 0 && filesize($livePath) <= 16384) {
                    $raw = json_decode((string) file_get_contents($livePath), true);
                    if (is_array($raw) && ($raw['schema'] ?? '') === 'ezstudio.profile-modules-live.v1' && is_array($raw['modules'] ?? null)) {
                        foreach ($raw['modules'] as $m) { if (is_array($m)) $liveModules[] = $m; }
                    }
                }
            }
        }
        // Bouton expertise : visible si le run sélectionné est terminé OU si un job
        // d'expertise est actif pour la chanson (icône animée DANS le bouton).
        $expertiseDoneRun = null;
        foreach ($runs as $candidate) {
            if (($candidate['state'] ?? null) === 'done') { $expertiseDoneRun = $candidate; break; }
        }
        $expertiseActive = false;
        if ($song && $expertiseDoneRun) {
            try {
                $st = $expertiseStatus->status((int) $song['id'], (int) $expertiseDoneRun['id'], true);
                $expertiseActive = in_array((string) ($st['status'] ?? ''), ['progressing', 'waiting', 'cancelling'], true);
            } catch (\Throwable) {
                $expertiseActive = false;
            }
        }
        $platform=dirname(__DIR__,4);
        require_once $platform.'/shared/src/Quota/AttemptLedger.php';
        $all=\Shared\Quota\AttemptLedger::rows($platform,\Shared\Quota\AttemptLedger::isTest());
        $ids=$song ? ($song['song_ids'] ?? [(int)$song['id']]) : [];
        $quotaRows=$all===null?null:array_values(array_filter($all,static fn($r)=>in_array($r['song'],$ids,true)));
        return $this->render('profile/profile.html.twig', [
            'quota_rows' => $quotaRows,
            'songs' => $catalog->songs(),
            'selected_song' => $song,
            'cover_info' => $song ? $covers->coverInfo((string) ($song['audio_sha256'] ?? '')) : null,
            'profile_runs' => $runs,
            'selected_profile_run' => $selected,
            'expertise_active' => $expertiseActive,
            'expertise_done_run' => $expertiseDoneRun,
            'profile_job' => $selected ? $execution->jobForRun((int)$selected['id']) : null,
            'profile_summary' => $selected ? $summary->build($selected) : null,
            // Affichage : toujours le dernier run TERMINÉ (résultats immuables),
            // même si un run est en cours — la page se rafraîchit en direct via le poll
            // quand le run sélectionné termine. Le sélecteur garde le run en cours.
            'live_modules' => $liveModules,
            'profile_items_view' => $itemsView->build((static function () use ($runs, $selected) {
                if ($selected !== null && ($selected['state'] ?? null) === 'done') return $selected;
                foreach ($runs as $candidate) {
                    if (($candidate['state'] ?? null) === 'done') return $candidate;
                }
                return $selected;
            })()),
            'expertise_prompt_active' => $expertisePrompt->active(),
            'expertise_prompt_history' => $expertisePrompt->history(),
            'mistral_result' => $this->latestMistralResult($db, $song, $selected),
            'expertise_items' => $this->expertiseItemsFor($db, $song, $selected),
            'expertise_jsonl' => ($exp = $this->expertiseFor($db, $song, $selected)) ? (string) $exp['jsonl'] : null,
            'expertise_fallback_run' => ($exp ?? null) ? ($exp['fallback_run'] ?? null) : null,
            // Fiche JSONL d'analyse (mêmes types canoniques que l'expertise) pour le run terminé affiché.
            'analysis_jsonl' => $this->analysisJsonlFor($selected),
            // Tant qu'un job d'analyse est réellement actif, aucune fiche JSONL : pas de donnée périmée.
            // (Ne PAS se fier aux états des runs : des runs zombie 'queued' d'anciens crashs fausseraient le flag.)
            'analysis_active' => $this->analysisJobActive($db, $allSongIds ?? [(int) ($song['id'] ?? 0)]),
            'expertise_pipeline' => $this->expertisePipelineFor($db, $song, $selected),
            // Rendu serveur = état local persisté uniquement (jamais d'appel HTTP bloquant
            // à l'orchestrateur au chargement de page) ; l'état live FIFO arrive par le polling JS.
            'expertise_status' => $song && $selected
                ? $expertiseStatus->status((int) $song['id'], (int) $selected['id'], false)
                : null,
            'comparison' => $this->comparisonFor($db, $comparison, $song, $selected),
            // Signature des verdicts persistés : le polling JS s'en sert pour ne recharger
            // le fragment analysis-results que quand le rapprochement a réellement changé.
            'verdicts_sig' => ($cmp0 = $this->comparisonFor($db, $comparison, $song, $selected)) !== null
                ? hash('sha256', json_encode($cmp0, JSON_UNESCAPED_UNICODE)) : '',
            'profile_validation_subjects' => $selected
                ? $validation->subjectsForRun($selected)
                : [],
            'profile_validations' => $selected
                ? $validation->validationsForRun((int)$selected['id'])
                : [],
            'profile_validation_stats' => $selected
                ? $validation->statsForRun(
                    (int)$selected['id'],
                    array_column(
                        $validation->subjectsForRun($selected),
                        'subject_key'
                    )
                )
                : [
                    'reviewed' => 0,
                    'ok' => 0,
                    'ko' => 0,
                    'unknown' => 0,
                    'known' => 0,
                    'accuracy' => null,
                ],
        ]);
    }

    #[Route(
        '/{id<\d+>}/validate',
        name: 'profile_validate',
        methods: ['POST']
    )]
    public function validate(
        int $id,
        Request $request,
        AnalysisRunRegistry $runRegistry,
        ProfileValidationService $validation,
    ): Response {
        $run = $runRegistry->run($id);
        if (!$run || (string)($run['item'] ?? '') !== 'profile') {
            return new Response('Run PROFILE introuvable.', 404);
        }

        $annotations = $request->request->all('annotations');
        try {
            $validation->save(
                $run,
                is_array($annotations) ? $annotations : [],
            );
        } catch (\RuntimeException|\InvalidArgumentException $e) {
            return new Response(
                'Validation refusée : '.htmlspecialchars(
                    $e->getMessage(),
                    ENT_QUOTES
                ),
                409
            );
        }

        return new RedirectResponse(
            $this->generateUrl('workbench_profile', [
                'song' => (int)$run['song_id'],
                'run' => (int)$run['id'],
            ])
        );
    }

    #[Route('/profile/song/{id<\\d+>}/identity',name:'profile_song_identity',methods:['POST'])]
    public function updateIdentity(int $id, Request $request, \EZSLab\Service\SongIdentityEditor $editor): Response
    {
        // Same-origin AJAX with non-simple header; no Symfony Form/CSRF extension installed.
        if ($request->headers->get('X-EZS-Song-Identity') !== 'save') {
            return new Response('RequÃªte non autorisée.',403);
        }
        $origin=$request->headers->get('Origin');
        if ($origin !== null && $origin !== $request->getSchemeAndHttpHost()) {
            return new Response('Origine non autorisée.',403);
        }
        $site=$request->headers->get('Sec-Fetch-Site');
        if ($site !== null && !in_array($site,['same-origin','none'],true)) {
            return new Response('Origine non autorisée.',403);
        }
        try {
            $editor->update($id, (string)$request->request->get('title',''),
                (string)$request->request->get('artist',''));
        } catch (\InvalidArgumentException $e) {
            return new Response($e->getMessage(),422);
        } catch (\RuntimeException $e) {
            return new Response($e->getMessage(),404);
        }
        return new \Symfony\Component\HttpFoundation\JsonResponse(['ok'=>true,'song_id'=>$id]);
    }

    #[Route('/{id<\d+>}/status', name: 'profile_status', methods: ['GET'])]
    public function status(int $id, AnalysisRunRegistry $runs): Response
    {
        $run = $runs->run($id);
        if (!$run || ($run['item'] ?? '') !== 'profile') {
            return new Response('PROFILE introuvable', 404);
        }
        $state = (string) $run['state'];
        $percent = (int) ($run['labels']['progress'] ?? 0);
        return new \Symfony\Component\HttpFoundation\JsonResponse([
            'state' => $state,
            'progress' => max(0, min(100, $percent)),
        ], 200, ['Cache-Control' => 'no-store']);
    }
    /** Fragment HTML du pipeline rendu par le backend pour le polling live (le JS ne fait que le substituer). */
    #[Route('/song/{id<\d+>}/pipeline-live', name: 'profile_pipeline_live', methods: ['GET'])]
    public function pipelineLive(int $id, \EZSLab\Service\Database $db, AnalysisRunRegistry $runs): Response
    {
        $r = $db->pdo()->prepare("SELECT id FROM songs WHERE id=?");
        $r->execute([$id]);
        if (!$r->fetchColumn()) {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }
        $run = null;
        foreach ($runs->runsForSongsItem([$id], 'profile') as $row) {
            $run = $row; break; // le plus récent
        }
        $liveModules = [];
        $runId = (int) ($run['id'] ?? 0);
        $runState = (string) ($run['state'] ?? '');
        if ($runId > 0) {
            $labels = $run['labels'] ?? [];
            if (is_string($labels)) $labels = json_decode($labels, true) ?: [];
            $jobId = (int) ($labels['analysis_job_id'] ?? 0);
            if ($jobId > 0) {
                $livePath = dirname(__DIR__, 2) . '/var/tmp/jobs/' . $jobId . '/modules-live.json';
                if (is_file($livePath) && filesize($livePath) > 0 && filesize($livePath) <= 16384) {
                    $raw = json_decode((string) file_get_contents($livePath), true);
                    if (is_array($raw) && ($raw['schema'] ?? '') === 'ezstudio.profile-modules-live.v1' && is_array($raw['modules'] ?? null)) {
                        foreach ($raw['modules'] as $m) { if (is_array($m)) $liveModules[] = $m; }
                    }
                }
            }
        }
        if ($runState === 'done') {
            $diag = is_array($run['diagnostics'] ?? null) ? $run['diagnostics'] : [];
            $liveModules = $diag['module_registry']['modules'] ?? $liveModules;
        }
        $html = $this->render('profile/_pipeline_live.html.twig', [
            'live_modules' => $liveModules,
            'run_id' => $runId,
            'run_state' => $runState,
        ])->getContent();
        return new Response((string) $html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
    /** Fragment HTML du tableau d'expertise rendu par le backend (le JS ne fait que le substituer, jamais de reload). */
    #[Route('/song/{id<\d+>}/expertise-table', name: 'profile_expertise_table', methods: ['GET'])]
    public function expertiseTable(
        int $id,
        WorkbenchCatalog $catalog,
        AnalysisRunRegistry $runRegistry,
        ProfileItemsView $itemsView,
        \EZSLab\Service\Database $db,
        Request $request,
    ): Response {
        $song = $catalog->selectedSong($id);
        if (!$song) {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }
        $allSongIds = array_map('intval', $song['song_ids'] ?? [(int)$song['id']]);
        $run = null;
        foreach ($runRegistry->runsForSongsItem($allSongIds, 'profile') as $row) {
            if (($row['state'] ?? null) === 'done') { $run = $row; break; }
            $run ??= $row;
        }
        $view = $itemsView->build($run);
        $html = $this->render('profile/_expertise_table.html.twig', [
            'profile_items_view' => $view,
            'expertise_items' => $this->expertiseItemsFor($db, $song, $run),
            'ezs_pipeline_locale' => $request->attributes->get('_locale') ?: 'fr',
        ])->getContent();
        return new Response((string) $html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }

    /** Fragment HTML rendu serveur : résultats LAB + verdicts (rapprochement) d'une chanson. */
    #[Route('/song/{id<\\d+>}/analysis-results', name: 'profile_analysis_results', methods: ['GET'])]
    public function analysisResults(
        int $id,
        WorkbenchCatalog $catalog,
        AnalysisRunRegistry $runRegistry,
        ProfileItemsView $itemsView,
        \EZSLab\Service\ProfileComparisonService $comparisonService,
        \EZSLab\Service\Database $db,
        Request $request,
    ): Response {
        $song = $catalog->selectedSong($id);
        if (!$song) {
            return new Response('', 404, ['Cache-Control' => 'no-store']);
        }
        $allSongIds = array_map('intval', $song['song_ids'] ?? [(int)$song['id']]);
        $run = null;
        foreach ($runRegistry->runsForSongsItem($allSongIds, 'profile') as $row) {
            if (($row['state'] ?? null) === 'done') { $run = $row; break; }
            $run ??= $row;
        }
        $view = $itemsView->build($run);
        $cmp = $this->comparisonFor($db, $comparisonService, $song, $run);
        $html = $this->render('profile/_analysis_results.html.twig', [
            'profile_items_view' => $view,
            'comparison' => $cmp,
            'verdicts_sig' => $cmp !== null ? hash('sha256', json_encode($cmp, JSON_UNESCAPED_UNICODE)) : '',
            'ezs_pipeline_locale' => $request->attributes->get('_locale') ?: 'fr',
        ])->getContent();
        return new Response((string) $html, 200, ['Content-Type' => 'text/html; charset=UTF-8', 'Cache-Control' => 'no-store']);
    }
    /** Read-only observation of actual LAB one-shot jobs and runner progress. */
    #[Route('/song/{id<\d+>}/oneshot-status', name: 'profile_oneshot_status', methods: ['GET'])]
    public function oneShotStatus(int $id, \EZSLab\Service\Database $db): Response
    {
        $stmt = $db->pdo()->prepare(<<<'SQL'
SELECT j.id AS job_id,j.scientific_run_id AS run_id,j.status AS job_status,
       j.progress AS job_progress,r.state AS run_state
FROM analysis_jobs j
JOIN scientific_runs r ON r.id=j.scientific_run_id AND r.item='profile'
WHERE j.song_id=? AND j.kind='profile' AND j.dispatch_owner='lab' AND j.status <> 'cancelled'
ORDER BY j.id DESC LIMIT 1
SQL);
        $stmt->execute([$id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return $this->json(['available'=>false], 200, ['Cache-Control'=>'no-store']);
        }
        $jobId = (int)$row['job_id'];
        $state = (string)$row['run_state'];
        $percent = max(0, min(100, (int)$row['job_progress']));
        $stage = null;
        $observedAt = null;
        if ((string)$row['job_status'] === 'running' && $state === 'running') {
            $root = dirname(__DIR__, 2);
            // The path is fixed by the trusted integer job ID; never from HTTP input.
            $progress = $root.'/var/tmp/jobs/'.$jobId.'/progress.json';
            if (is_file($progress) && filesize($progress) <= 4096) {
                $raw = json_decode((string)file_get_contents($progress), true);
                if (is_array($raw) && is_int($raw['percent'] ?? null)
                    && is_string($raw['message'] ?? null)) {
                    $percent = max($percent, min(99, max(0, $raw['percent'])));
                    $stage = mb_substr(trim($raw['message']), 0, 140);
                    $observedAt = is_numeric($raw['updated_at'] ?? null)
                        ? (int)$raw['updated_at'] : null;
                }
            }
        }
        // MODULES-LIVE-R2: job-ID scoped, allowlisted, read only.
        $liveModules = [];
        $livePath = dirname(__DIR__, 2).'/var/tmp/jobs/'.$jobId.'/modules-live.json';
        if (is_file($livePath) && filesize($livePath) > 0 && filesize($livePath) <= 16384) {
            $liveRaw = json_decode((string)file_get_contents($livePath), true);
            if (is_array($liveRaw) && ($liveRaw['schema'] ?? '') === 'ezstudio.profile-modules-live.v1'
                && is_array($liveRaw['modules'] ?? null) && count($liveRaw['modules']) <= 40) {
                foreach ($liveRaw['modules'] as $module) {
                    if (!is_array($module)) { $liveModules=[]; break; }
                    $id=(string)($module['id'] ?? '');
                    $name=(string)($module['name'] ?? '');
                    $status=(string)($module['status'] ?? 'waiting');
                    if (!preg_match('/^[a-zA-Z0-9_.:-]{1,100}$/D',$id)
                        || $name==='' || mb_strlen($name)>100
                        || !in_array($status,['waiting','running','ok','error','skipped'],true)) {
                        $liveModules=[]; break;
                    }
                    $device = $module['device'] ?? null;
                    $seconds = $module['elapsed_seconds'] ?? null;
                    $liveModules[]=[
                        'id'=>$id,'name'=>$name,'status'=>$status,
                        'device'=>is_string($device) && preg_match('/^[a-zA-Z0-9_.:-]{1,60}$/D',$device) ? $device : null,
                        'elapsed_seconds'=>is_numeric($seconds) && (float)$seconds>=0 && (float)$seconds<=86400 ? (float)$seconds : null,
                    ];
                }
            }
        }
        return $this->json([
            'available'=>true,
            'modules'=>$liveModules,
            'job_id'=>$jobId,
            'run_id'=>(int)$row['run_id'],
            'state'=>$state,
            'job_status'=>(string)$row['job_status'],
            'cancellation_requested'=>(string)$row['job_status'] === 'cancelling',
            'progress'=>$state === 'done' ? 100 : $percent,
            'stage'=>$stage,
            'observed_at'=>$observedAt,
        ], 200, ['Cache-Control'=>'no-store']);
    }

    /** Request cancellation of this LAB one-shot only. Never kill a PID from a request. */
    #[Route('/oneshot/{id<\d+>}/cancel', name: 'profile_once_cancel', methods: ['POST'])]
    public function cancelOneShot(int $id, Request $request, \EZSLab\Service\Database $db, \EZSLab\Service\LocalProfileQueue $queue): Response
    {
        $origin = (string)$request->headers->get('Origin', '');
        $site = (string)$request->headers->get('Sec-Fetch-Site', '');
        if ($request->headers->get('X-EZS-Profile-Cancel') !== 'request'
            || ($site !== '' && $site !== 'same-origin')
            || ($origin !== '' && $origin !== $request->getSchemeAndHttpHost())) {
            return $this->json(['ok'=>false, 'reason'=>'origin_forbidden'], 403);
        }
        $job = $db->analysisJob($id);
        if ($job === null || (string)$job['kind'] !== 'profile'
            || (string)($job['dispatch_owner'] ?? '') !== 'lab'
            || (int)($job['scientific_run_id'] ?? 0) <= 0) {
            return $this->json(['ok'=>false, 'reason'=>'not_local_profile'], 404);
        }
        if ((string)$job['status'] === 'queued') {
            $updated = $db->requestAnalysisJobCancellation($id);
            $queue->cancelInOrchestrator($updated);
            return $this->json(['ok'=>true, 'job_id'=>$id, 'state'=>(string)$updated['status'],
                'message'=>'Job retiré de la file avant exécution.'],202,['Cache-Control'=>'no-store']);
        }
        if (!in_array((string)$job['status'], ['running','cancelling'], true)) {
            return $this->json(['ok'=>false, 'reason'=>'job_not_active'], 409);
        }
        // An owned one-shot context must exist; orphan/legacy jobs are not cancellable here.
        $root = dirname(__DIR__, 2);
        $jobFile = $root.'/var/tmp/profile-once/'.$id.'/job.json';
        if (!is_file($jobFile)) {
            return $this->json(['ok'=>false, 'reason'=>'oneshot_context_missing'], 409);
        }
        try {
            $updated = $db->requestAnalysisJobCancellation($id);
        } catch (\Throwable $error) {
            return $this->json(['ok'=>false, 'reason'=>'cancel_refused'], 409);
        }
        if ((string)($updated['status'] ?? '') !== 'cancelling') {
            return $this->json(['ok'=>false, 'reason'=>'job_already_terminal'], 409);
        }
        $queue->cancelInOrchestrator($updated);
        return $this->json([
            'ok'=>true, 'job_id'=>$id, 'state'=>'cancelling',
            'message'=>'Annulation demandée ; arrÃªt du worker non encore confirmé.',
        ], 202, ['Cache-Control'=>'no-store']);
    }
    /** Admission commune : une chanson devient un job FIFO, sans exécution PHP HTTP. */
    /** Bouton « Rapprocher » : calcule le rapprochement en PHP, le persiste en BDD (profile_comparisons), puis affiche. */
    #[Route('/profile/rapprocher', name: 'profile_rapprocher', methods: ['POST'])]
    public function rapprocher(Request $request, \EZSLab\Service\Database $db, \App\Service\OrchestratorQueueClient $queue): Response
    {
        $songId = filter_var($request->request->get('song'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $runId = filter_var($request->request->get('run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        $expertiseRunId = filter_var($request->request->get('expertise_run'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($songId === false || $songId === null || $runId === false || $runId === null) {
            return new Response('Paramètres invalides.', 400);
        }
        $song = $db->pdo()->prepare('SELECT id FROM songs WHERE id=?');
        $song->execute([$songId]);
        if (!$song->fetchColumn()) {
            return new Response('Chanson introuvable.', 404);
        }
        $run = $db->pdo()->prepare("SELECT id FROM scientific_runs WHERE id=? AND song_id=? AND item='profile' AND state='done'");
        $run->execute([$runId, $songId]);
        if (!$run->fetchColumn()) {
            return new Response('Run profile terminé introuvable.', 422);
        }
        // Croisement libre : expertise_run optionnel (run d'expertise quelconque) ;
        // par défaut l'expertise du run d'analyse lui-même.
        $expRun = $runId;
        if ($expertiseRunId !== false && $expertiseRunId !== null) {
            $chk = $db->pdo()->prepare("SELECT 1 FROM profile_gemini_results WHERE song_id=? AND source_run_id=? AND jsonl<>'' LIMIT 1");
            $chk->execute([$songId, $expertiseRunId]);
            if ($chk->fetchColumn()) {
                $expRun = (int) $expertiseRunId;
            }
        }
        // Cohérence FIFO : même un rapprochement individuel passe par la file
        // (job profile_rapprochement), comme le TOUT RAPPROCHER.
        $queue->dispatch('lab', [
            'job' => 'profile_rapprochement', 'category' => 'Rapprochement',
            'song_id' => (int) $songId, 'run_id' => (int) $runId, 'expertise_run_id' => $expRun,
        ]);
        return new RedirectResponse($this->generateUrl('workbench_profile', ['song' => $songId, 'run' => $runId, 'rapprochement' => 'queued']));
    }

    #[Route('/analyze', name: 'profile_analyze', methods: ['GET','POST'])]
    public function analyze(Request $request, \EZSLab\Service\LocalProfileQueue $queue, \EZSLab\Service\Database $db): Response
    {
        if ($request->isMethod('GET')) return new RedirectResponse($this->generateUrl('workbench_profile'));
        $site = (string)$request->headers->get('Sec-Fetch-Site','');
        $origin = (string)$request->headers->get('Origin','');
        $referer = (string)$request->headers->get('Referer','');
        $base = $request->getSchemeAndHttpHost();
        if (($site !== '' && $site !== 'same-origin') || ($origin !== '' && $origin !== $base)
            || ($site === '' && $origin === '' && !str_starts_with($referer,$base.'/'))) {
            return new Response('Origine du formulaire refusée.',403);
        }
        $songId = filter_var($request->request->get('song'), FILTER_VALIDATE_INT, ['options'=>['min_range'=>1]]);
        if ($songId === false || $songId === null) return new Response('Chanson invalide.',400);
        try {
            $created = $queue->enqueue((int)$songId);
        } catch (\DomainException $error) {
            return new Response($error->getMessage(),409);
        } catch (\Throwable $error) {
            // The global FIFO may have admitted the job even though the HTTP
            // response could not be read (proxy/parse error). If a live local
            // record exists for this song, treat the launch as successful.
            $admitted = $queue->latestAdmittedJob((int)$songId);
            if ($admitted !== null) {
                return new RedirectResponse($this->generateUrl('workbench_profile', [
                    'song'=>(int)$songId, 'oneshot'=>'started', 'after_job'=>max(0, (int)$admitted['job_id'] - 1),
                ]));
            }
            return new Response('Admission conservée ou refusée ; vérifier la queue locale et les journaux : '.$error->getMessage(),500);
        }
        // Nouveau run lancé : les anciennes valeurs de la chanson sont effacées en BDD
        // (rapprochement + expertises des anciens runs) et s'affichent comme manquantes.
        $newRunId = (int)($created['run_id'] ?? 0);
        if ($newRunId > 0) {
            $pdo = $db->pdo();
            $songIds = $this->songIdsFor($pdo, (int)$songId);
            $ph = implode(',', array_map('intval', $songIds));
            $pdo->prepare("DELETE FROM profile_comparisons WHERE song_id IN ($ph) AND source_run_id <> ?")->execute([$newRunId]);
            // Les expertises documentaires sont conservées (source de vérité) ; seules les comparaisons sont purgées.
            $pdo->prepare("DELETE FROM profile_local_results WHERE song_id IN ($ph) AND source_run_id <> ?")->execute([$newRunId]);
        }
        $previousJobId = max(0, $created['job_id'] - 1);
        return new RedirectResponse($this->generateUrl('workbench_profile', [
            'song'=>(int)$songId, 'oneshot'=>'started', 'after_job'=>$previousJobId,
        ]));
    }

    /** @return int[] */
    private function songIdsFor(\PDO $pdo, int $songId): array
    {
        $row = $pdo->prepare('SELECT audio_sha256 FROM songs WHERE id=?');
        $row->execute([$songId]);
        $hash = $row->fetchColumn();
        if (!is_string($hash) || $hash === '') return [$songId];
        $st = $pdo->prepare('SELECT id FROM songs WHERE audio_sha256=?');
        $st->execute([$hash]);
        $ids = array_map('intval', $st->fetchAll(\PDO::FETCH_COLUMN));
        return $ids !== [] ? $ids : [$songId];
    }

}
