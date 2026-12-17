<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\Database;
use EZSLab\Service\ProfileComparisonService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\HttpFoundation\Response;

/**
 * Campagne « TOUT RAPPROCHER » : un job FIFO SÉPARÉ 'profile_rapprochement' par chanson
 * éligible (run PROFILE terminé + expertise persistée). Aucun appel API, aucune réanalyse,
 * aucune réexpertise : le rapprochement ne rejoue que des données déjà persistées.
 */
final class ProfileRapprochementController extends AbstractController
{
    #[Route('/profile/rapprocher-all', name: 'profile_rapprocher_all', methods: ['POST'])]
    public function all(Request $request, Database $db, ProfileComparisonService $comparison, \App\Service\OrchestratorQueueClient $queue): JsonResponse
    {
        if (!in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || $request->headers->get('Origin') !== $request->getSchemeAndHttpHost()
            || $request->headers->get('X-EZS-Rapprochement') !== 'all') {
            return $this->json(['error' => 'Rapprochement réservé au LAB local.'], Response::HTTP_FORBIDDEN);
        }
        $queued = $skipped = 0;
        try {
            foreach ($comparison->rapprochementCandidates($db) as $c) {
                try {
                    $queue->dispatch('lab', [
                        'job' => 'profile_rapprochement', 'category' => 'Rapprochement',
                        'song_id' => $c['song'], 'run_id' => $c['run'], 'expertise_run_id' => $c['expertise_run'],
                    ]);
                    ++$queued;
                } catch (\Throwable) {
                    ++$skipped; // ex. job déjà actif pour ce song (index unique FIFO)
                }
            }
        } catch (\Throwable) {
            return $this->json(['error' => 'Admission interrompue. Relance pour reprendre.', 'queued' => $queued, 'skipped' => $skipped], Response::HTTP_SERVICE_UNAVAILABLE);
        }

        return $this->json(['queued' => $queued, 'skipped' => $skipped]);
    }
}
