<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use App\Service\OrchestratorQueueClient;
use EZSLab\Service\AnalysisRunRegistry;
use EZSLab\Service\Database;
use EZSLab\Service\LabCatalog;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Lancement de la phase LYRICS via la FIFO globale Orchestrator (comme STEMS/CHORDS).
 */
final class LyricsController extends AbstractController
{
    #[Route('/lyrics/analyze', name: 'lab_lyrics_analyze', methods: ['POST'])]
    public function analyze(
        Request $request,
        LabCatalog $catalog,
        AnalysisRunRegistry $runRegistry,
        Database $db,
        OrchestratorQueueClient $orchestratorQueue,
    ): Response {
        $songId = filter_var($request->request->get('song'), FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);
        if ($songId === false || $songId === null) {
            return new Response('Chanson invalide.', 400);
        }
        $song = $catalog->song((int) $songId);
        if ($song === null) {
            return new Response('Chanson introuvable.', 404);
        }

        $scientific = $runRegistry->createRun(
            (int) $song['id'],
            'lyrics',
            ['name' => 'lyrics-ovh'],
            [
                'audio_hash' => (string) $song['audio_sha256'],
                'artist' => (string) ($song['artist'] ?? ''),
                'title' => (string) ($song['title'] ?? ''),
                'output_contract' => 'ezstudio.lyrics.v1',
            ],
        );

        $source = $catalog->sourcePath($song) ?? '';
        $benchmarkRunId = $db->createRun((int) $song['id'], 'lyrics', $source);
        $jobId = $db->queueScientificLyricsJob(
            (int) $benchmarkRunId,
            (int) $scientific['id'],
            (string) ($song['artist'] ?? ''),
            (string) ($song['title'] ?? ''),
        );

        $runRegistry->setAlias((int) $scientific['id'], 'benchmark_run', (string) $benchmarkRunId);
        $runRegistry->setAlias((int) $scientific['id'], 'analysis_job', (string) $jobId);
        $runRegistry->setState((int) $scientific['id'], 'queued');

        $dispatched = $orchestratorQueue->dispatch('lab', [
            'job' => 'lyrics',
            'analysis_job_id' => $jobId,
            'scientific_run_id' => (int) $scientific['id'],
            'song_id' => (int) $song['id'],
            'artist' => (string) ($song['artist'] ?? ''),
            'title' => (string) ($song['title'] ?? ''),
        ]);

        return new RedirectResponse($this->generateUrl('workbench_lyrics', ['song' => (int) $song['id']]));
    }
}
