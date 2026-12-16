<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\GeminiExpertiseClient;
use EZSLab\Service\ProfileExpertiseJob;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Expertise PROFILE via le moteur déclaratif « gemini » (contrat
 * contracts/engines/gemini.v1.json). Même flux FIFO que l'ancien moteur :
 * admission, statut, lecture du rapport persisté — seul le moteur change.
 */
final class ProfileGeminiController
{
    #[Route('/profile/expertise-gemini', name: 'profile_expertise_gemini', methods: ['POST'])]
    public function __invoke(Request $request, ProfileExpertiseJob $jobs, GeminiExpertiseClient $gemini): JsonResponse
    {
        if (!in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || $request->headers->get('Origin') !== $request->getSchemeAndHttpHost()
            || $request->headers->get('X-EZS-Expertise') !== 'gemini') {
            return $this->reply(['error' => 'Expertise Gemini réservée au LAB local.'], 403);
        }
        $all = $request->request->get('all') === '1';
        $song = $request->request->getInt('song');
        $run = $request->request->getInt('run');
        $revision = $request->request->getInt('revision');
        $queue = $request->request->getInt('queue');
        $read = $request->request->get('read') === '1';
        // Toute expertise demandée déclenche un appel API réel et complet, persisté en BDD :
        // aucun mode « cache » à l'admission (la lecture du résultat persisté reste possible
        // en consultation via read/monitor, sans dispatch).
        $force = true;

        try {
            if (!$all && min($song, $run) < 1) {
                return $this->reply(['error' => 'Sélectionne une analyse PROFILE terminée.'], 422);
            }
            if ($queue > 0) {
                $proof = $jobs->status($queue, $song, $run, $revision);
                return $this->reply(['status' => $proof['status'],
                    'result' => $jobs->result($song, $run, $revision), 'error_details' => $jobs->rejectionDetails($queue, $song, $run, $revision)]);
            }
            // Consultation (monitor/read) never dispatches and stays independent of title/artist
            // metadata; admission alone keeps the metadata and prompt-revision requirements.
            $monitor = $request->request->get('monitor') === '1';
            $consult = $monitor || $read;
            $rows = $jobs->candidates($all ? null : $song, $all ? null : $run, requireMetadata: !$consult);
            if (!$all) {
                if (!$rows) {
                    return $this->reply(['error' => $consult
                        ? 'Consultation indisponible : aucune analyse PROFILE terminée avec révision active pour cette sélection.'
                        : 'Expertise indisponible : vérifiez le titre, l’interprète et l’analyse PROFILE terminée.'], 422);
                }
                $revision = (int) $rows[0]['revision'];
                if ($monitor) {
                    // The documentary report remains readable even when Orchestrator is unavailable.
                    // Analyse et expertise sont indépendantes : on renvoie AUSSI tous les
                    // rapports persistés de la chanson (selectbox), pas seulement celui du run.
                    $report = $jobs->latestValidResult($song, $run, $revision);
                    $reports = $jobs->allValidResultsForSong($song);
                    try {
                        $state = $jobs->currentQueueState($song, $run, $revision);
                    } catch (\Throwable) {
                        return $this->reply(['queue_available'=>false,'queue_state'=>null,'report'=>$report,'reports'=>$reports]);
                    }
                    if ($state === null) {
                        // Job global disparu (ex. supprimé côté Orchestrator) : on ne reste
                        // pas bloqué « en cours » côté LAB.
                        $jobs->reconcileVanishedGlobalJob($song, $run);
                    }
                    $details = $state !== null && $state['status'] === 'ended' && $state['has_error']
                        ? $jobs->rejectionDetails($state['queue_id'], $song, $run, $state['prompt_revision_id']) : [];
                    return $this->reply(['queue_available'=>true,'queue_state'=>$state,'report'=>$report,'reports'=>$reports,'error_details'=>$details]);
                }
                if ($read) return $this->reply($jobs->latestValidResult($song, $run, $revision) ?? []);
                // $force est toujours true ici : admission = nouvel appel API systématique.
                return $this->reply($jobs->enqueue($song, $run, $revision, $force) + ['revision' => $revision]);
            }

            // Blocage métadonnées : si AU MOINS une chanson a un run PROFILE terminé mais un
            // titre/interprète vide, la campagne entière est refusée (aucun job admis).
            $blocked = $jobs->blockedCandidates();
            if ($blocked !== []) {
                return $this->reply([
                    'error' => 'Expertise bloquée : certaines chansons n’ont pas de titre/interprète renseigné.',
                    'blocked' => $blocked,
                    'queued' => 0,
                ], 422);
            }
            $queued = $done = 0;
            try {
                foreach ($rows as $row) {
                    // Campagne : chaque expertise demandée = appel API réel (force), jamais de lecture cache.
                    $job = $jobs->enqueue((int) $row['song'], (int) $row['run'], (int) $row['revision'], true);
                    if ($job['queue_id'] === null) {
                        ++$done;
                    } else {
                        ++$queued;
                    }
                }
            } catch (\Throwable) {
                return $this->reply(['error' => 'Admission interrompue. Relance pour reprendre.',
                    'queued' => $queued, 'done' => $done], 503);
            }
            return $this->reply(['queued' => $queued, 'done' => $done]);
        } catch (\Throwable) {
            return $this->reply(['error' => 'FIFO Orchestrator ou expertise indisponible.'], 503);
        }
    }

    /** Annulation d'une expertise en attente/en cours : passe par l'API cancel de l'Orchestrator. */
    #[Route('/profile/expertise-gemini/cancel', name: 'profile_expertise_gemini_cancel', methods: ['POST'])]
    public function cancel(Request $request, ProfileExpertiseJob $jobs): JsonResponse
    {
        if (!in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || $request->headers->get('Origin') !== $request->getSchemeAndHttpHost()
            || $request->headers->get('X-EZS-Expertise') !== 'gemini') {
            return $this->reply(['error' => 'Expertise Gemini réservée au LAB local.'], 403);
        }
        $song = $request->request->getInt('song');
        $run = $request->request->getInt('run');
        if (min($song, $run) < 1) {
            return $this->reply(['error' => 'Sélection invalide.'], 422);
        }
        $rows = $jobs->candidates($song, $run, requireMetadata: false);
        $revision = (int) ($rows[0]['revision'] ?? 0);
        if ($revision < 1) {
            return $this->reply(['error' => 'Aucune analyse PROFILE terminée pour cette sélection.'], 422);
        }
        try {
            $outcome = $jobs->cancel($song, $run, $revision);
            return $this->reply(['ok' => true] + $outcome);
        } catch (\DomainException $e) {
            return $this->reply(['error' => $e->getMessage()], 409);
        } catch (\Throwable) {
            return $this->reply(['error' => 'Annulation indisponible.'], 503);
        }
    }

    private function reply(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store, private']);
    }
}
