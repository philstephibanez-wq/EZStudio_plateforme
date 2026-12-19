<?php
declare(strict_types=1);

namespace Ezs\Web\Module\Coordination\Controller;

use App\Service\JobRetryCoordinator;
use App\Service\QueueActionCsrfManager;
use App\Service\QueueManager;
use Ezs\Web\Module\Coordination\LegacyJobHistoryReader;
use Ezs\Web\Module\Coordination\GlobalQueueDashboard;
use Ezs\Web\Module\Coordination\LabQueueProbe;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Twig\Environment;

final class JobsPageController
{
    #[Route('/jobs', name: 'ezs_v2_jobs_page', methods: ['GET'])]
    public function index(Request $request, Environment $twig, LabQueueProbe $labQueue, QueueActionCsrfManager $csrf, QueueManager $queueManager): Response
    {
        $root = dirname(__DIR__, 4);
        $versionFile = $root . DIRECTORY_SEPARATOR . 'VERSION';
        $version = is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : 'inconnue';
        $history = \App\Service\QueueBarrierPaths::isTest() ? [] : (new LegacyJobHistoryReader($root))->recent();
        $filters = [
            'state' => (string) $request->query->get('state', 'all'),
            'actor' => (string) $request->query->get('actor', 'all'),
            'category' => (string) $request->query->get('category', 'all'),
            'item' => (string) $request->query->get('item', 'all'),
            'limit' => (int) $request->query->get('limit', 30),
        ];
        $globalQueue = GlobalQueueDashboard::read(null, $filters);
        $retryTokens = [];
        $deleteTokens = [];
        foreach (($globalQueue['jobs'] ?? []) as $row) {
            $jid = (int) ($row['id'] ?? 0);
            if ($jid > 0) {
                $retryTokens[$jid] = $csrf->generate($request, 'retry_job_' . $jid);
                $deleteTokens[$jid] = $csrf->generate($request, 'delete_job_' . $jid);
            }
        }
        $session = $request->getSession();
        $flashError = $session->get('_ezs_jobs_flash_error', '');
        if ($flashError !== '') {
            $session->remove('_ezs_jobs_flash_error');
        }
        $flashOk = $session->get('_ezs_jobs_flash_ok', '');
        if ($flashOk !== '') {
            $session->remove('_ezs_jobs_flash_ok');
        }
        return new Response($twig->render('jobs/index.html.twig', [
            'orchestrator_version' => $version,
            'active_page' => 'jobs',
            'history' => $history,
            'global_queue' => $globalQueue,
            // EZS_FIFO_ACTIVE_RETRY_R1B: show the only actionable failed job.
            'queue_paused_on_error' => $queueManager->isPausedOnError(),
            // Pause volontaire (bouton « Suspendre les jobs ») : lisible aussi par toutes les
            // applis via App\Service\QueueBarrierPaths::readVoluntaryPause() (bandeau d'alerte).
            'queue_paused_voluntary' => \App\Service\QueueBarrierPaths::readVoluntaryPause(dirname(__DIR__, 6)),
            'pause_token' => $csrf->generate($request, 'queue_pause_voluntary'),
            'queue_blocked_job_id' => (static function (): int {
                $file = \App\Service\QueueBarrierPaths::pause(dirname(__DIR__, 6));
                $raw = is_file($file) ? @file_get_contents($file) : false;
                $pause = is_string($raw) ? json_decode($raw, true) : null;
                return is_array($pause) && ($pause['schema'] ?? null) === 'ezs.queue.pause_on_ko.v1'
                    && is_int($pause['global_job_id'] ?? null) ? $pause['global_job_id'] : 0;
            })(),
            'lab_queue' => \App\Service\QueueBarrierPaths::isTest() ? ['connected'=>false,'reason'=>'test_isolation','jobs'=>[],'source'=>'lab_queue_live'] : $labQueue->status(),
            'retry_tokens' => $retryTokens,
            'delete_tokens' => $deleteTokens,
            'bulk_delete_token' => $csrf->generate($request, 'delete_jobs_bulk'),
            'flash_error' => $flashError,
            'flash_ok' => $flashOk,
        ]), 200, [
            'Content-Type' => 'text/html; charset=UTF-8',
            'Cache-Control' => 'private, no-store',
        ]);
    }

    /**
     * R1.3 : endpoint JSON léger pour le polling (toutes les 4 s) — rend uniquement la
     * région live, sans l'historique ni les 200 tokens CSRF de la page complète.
     */
    #[Route('/jobs/live', name: 'ezs_v2_jobs_live', methods: ['GET'])]
    public function live(Request $request, Environment $twig, LabQueueProbe $labQueue, QueueActionCsrfManager $csrf, QueueManager $queueManager): Response
    {
        $filters = [
            'state' => (string) $request->query->get('state', 'all'),
            'actor' => (string) $request->query->get('actor', 'all'),
            'category' => (string) $request->query->get('category', 'all'),
            'item' => (string) $request->query->get('item', 'all'),
            'limit' => (int) $request->query->get('limit', 30),
        ];
        $globalQueue = GlobalQueueDashboard::read(null, $filters);
        $blockedId = (static function (): int {
            $file = \App\Service\QueueBarrierPaths::pause(dirname(__DIR__, 6));
            $raw = is_file($file) ? @file_get_contents($file) : false;
            $pause = is_string($raw) ? json_decode($raw, true) : null;
            return is_array($pause) && ($pause['schema'] ?? null) === 'ezs.queue.pause_on_ko.v1'
                && is_int($pause['global_job_id'] ?? null) ? $pause['global_job_id'] : 0;
        })();
        $retryTokens = [];
        $deleteTokens = [];
        foreach (($globalQueue['jobs'] ?? []) as $row) {
            $jid = (int) ($row['id'] ?? 0);
            if ($jid <= 0) continue;
            if (($row['state'] ?? '') === 'waiting') {
                $deleteTokens[$jid] = $csrf->generate($request, 'delete_job_' . $jid);
            }
            if (($row['state'] ?? '') === 'ended' && !empty($row['has_error']) && $jid === $blockedId) {
                $retryTokens[$jid] = $csrf->generate($request, 'retry_job_' . $jid);
            }
        }
        $region = $twig->render('jobs/_live_region.html.twig', [
            'global_queue' => $globalQueue,
            'queue_blocked_job_id' => $blockedId,
            'retry_tokens' => $retryTokens,
            'delete_tokens' => $deleteTokens,
            'bulk_delete_token' => $csrf->generate($request, 'delete_jobs_bulk'),
        ]);
        $available = (bool) ($globalQueue['available'] ?? false);
        $badge = '<span id="queue-availability-badge" class="badge ' . ($available ? 'text-bg-success' : 'text-bg-secondary') . '">'
            . ($available ? 'Base accessible' : 'Indisponible') . '</span>';
        return new \Symfony\Component\HttpFoundation\JsonResponse([
            'ok' => true,
            'region' => $region,
            'badge' => $badge,
            'paused' => $queueManager->isPausedOnError(),
            'blocked_job_id' => $blockedId,
        ], 200, ['Cache-Control' => 'private, no-store']);
    }

    #[Route('/jobs/{id}/retry', name: 'ezs_v2_jobs_retry', methods: ['POST'], requirements: ['id' => '\\d+'])]
    public function retry(int $id, Request $request, JobRetryCoordinator $coordinator, QueueActionCsrfManager $csrf): Response
    {
        // Local workstation-only workflow; authenticated remote HTTP is not sufficient.
        // Retain the POST route and the session-bound CSRF check below.
        if (!in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)) {
            return new Response('Action locale uniquement.', 403);
        }
        $provided = (string) $request->request->get('_token', '');
        if (!$csrf->isValid($request, 'retry_job_' . $id, $provided)) {
            return new Response('Jeton CSRF invalide ou manquant.', 403);
        }
        $outcome = $coordinator->retry($id);
        if (!$outcome['ok']) {
            $request->getSession()->set('_ezs_jobs_flash_error', 'Relance refusée pour le job #' . $id . ' (' . $outcome['reason'] . ').');
            return $this->redirectBack($request);
        }
        if (($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? '') !== 'test') {
            $platformRoot = str_replace('/', '\\', dirname(__DIR__, 6));
            $php = is_file('H:\\PHP\\php-8.5-x64\\php.exe') ? 'H:\\PHP\\php-8.5-x64\\php.exe' : 'php';
            $cmd = sprintf('cmd /c "cd /d %s && set APP_ID=orchestrator && start "" /B "%s" bin\\console orchestrator:queue:consume --drain"', $platformRoot, $php);
            $handle = @popen($cmd, 'r');
            if (is_resource($handle)) { @pclose($handle); }
        }
        return $this->redirectBack($request);
    }

    /** Pause volontaire de la FIFO (bouton « Suspendre les jobs ») : jobs en cours -> 'paused'. */
    #[Route('/jobs/pause-voluntary', name: 'ezs_v2_jobs_pause_voluntary', methods: ['POST'])]
    public function pauseVoluntary(Request $request, QueueManager $queueManager, QueueActionCsrfManager $csrf): Response
    {
        if (!in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)) {
            return new Response('Action locale uniquement.', 403);
        }
        if (!$csrf->isValid($request, 'queue_pause_voluntary', (string) $request->request->get('_token', ''))) {
            return new Response('Jeton CSRF invalide ou manquant.', 403);
        }
        $result = $queueManager->pauseVoluntary((string) ($request->request->get('reason') ?: 'pause volontaire'), 'manual');
        $request->getSession()->set('_ezs_jobs_flash_ok', 'FIFO suspendue volontairement (' . count($result['paused_jobs']) . ' job(s) en cours passé(s) en pause).');
        return $this->redirectBack($request);
    }

    /** Reprise volontaire : les jobs 'paused' repartent automatiquement en file. */
    #[Route('/jobs/resume-voluntary', name: 'ezs_v2_jobs_resume_voluntary', methods: ['POST'])]
    public function resumeVoluntary(Request $request, QueueManager $queueManager, QueueActionCsrfManager $csrf): Response
    {
        if (!in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)) {
            return new Response('Action locale uniquement.', 403);
        }
        if (!$csrf->isValid($request, 'queue_pause_voluntary', (string) $request->request->get('_token', ''))) {
            return new Response('Jeton CSRF invalide ou manquant.', 403);
        }
        $result = $queueManager->resumeVoluntary(null);
        $request->getSession()->set('_ezs_jobs_flash_ok', 'FIFO reprise (' . count($result['resumed_jobs']) . ' job(s) suspendu(s) relancé(s) automatiquement).');
        return $this->redirectBack($request);
    }

    #[Route('/jobs/{id}/delete', name: 'ezs_v2_jobs_delete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function delete(int $id, Request $request, QueueManager $queueManager, QueueActionCsrfManager $csrf): Response
    {
        // Local workstation-only workflow; authenticated remote HTTP is not sufficient.
        // Retain the POST route and the session-bound CSRF check below.
        if (!in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)) {
            return new Response('Action locale uniquement.', 403);
        }
        $provided = (string) $request->request->get('_token', '');
        if (!$csrf->isValid($request, 'delete_job_' . $id, $provided)) {
            return new Response('Jeton CSRF invalide ou manquant.', 403);
        }
        // Un job en attente ou en cours n'est PAS supprimable ici : annulation LAB requise d'abord (bouton Annuler).
        $job = $queueManager->findForStoppedCancellation($id);
        if ($job !== null && in_array($job->getStatus(), ['waiting', 'progressing', 'cancelling'], true)) {
            $request->getSession()->set('_ezs_jobs_flash_error', 'Suppression refusée pour le job #' . $id . ' (' . $job->getStatus() . ') : annulez-le d abord depuis le LAB.');
            return $this->redirectBack($request);
        }
        if (!$queueManager->delete($id)) {
            $request->getSession()->set('_ezs_jobs_flash_error', 'Suppression refusée : annulation non acquittée ou état actif.');
        }
        return $this->redirectBack($request);
    }

    #[Route('/jobs/delete-bulk', name: 'ezs_v2_jobs_delete_bulk', methods: ['POST'])]
    public function deleteBulk(Request $request, QueueManager $queueManager, QueueActionCsrfManager $csrf): Response
    {

        // Local workstation-only workflow; authenticated remote HTTP is not sufficient.
        // Retain the POST route and the session-bound CSRF check below.
        if (!in_array($request->getClientIp(), ['127.0.0.1', '::1'], true)) {

            return new Response('Action locale uniquement.', 403);

        }
        $provided = (string) $request->request->get('_token', '');
        if (!$csrf->isValid($request, 'delete_jobs_bulk', $provided)) {

            return new Response('Jeton CSRF invalide ou manquant.', 403);

        }
        $ids = array_values(array_unique(array_filter(array_map('intval', (array) $request->request->all('ids')), static fn(int $v): bool => $v > 0)));
        $deleted = 0;
        $refused = 0;
        foreach ($ids as $id) {

            // Job en attente ou en cours : suppression refusée, annulation LAB requise d'abord.
            $job = $queueManager->findForStoppedCancellation($id);
            if ($job !== null && in_array($job->getStatus(), ['waiting', 'progressing', 'cancelling'], true)) {

                $refused++;
                continue;

            }
            if ($queueManager->delete($id)) {

                $deleted++;

            } else {

                $refused++;

            }

        }
        if ($deleted > 0) {

            $request->getSession()->set('_ezs_jobs_flash_ok', $deleted . ' job(s) supprimé(s)' . ($refused > 0 ? ', ' . $refused . ' refusé(s).' : '.'));

        } elseif ($refused > 0) {

            $request->getSession()->set('_ezs_jobs_flash_error', 'Suppression refusée pour les ' . $refused . ' job(s) sélectionné(s) : état actif ou annulation non acquittée.');

        }
        return $this->redirectBack($request);

    }

    private function redirectBack(Request $request): RedirectResponse
    {
        $query = array_filter([
            'state' => (string) $request->query->get('state', ''),
            'actor' => (string) $request->query->get('actor', ''),
            'category' => (string) $request->query->get('category', ''),
            'item' => (string) $request->query->get('item', ''),
            'limit' => (string) $request->query->get('limit', ''),
        ], static fn(string $v): bool => $v !== '' && $v !== 'all' && $v !== '30');
        return new RedirectResponse('/jobs' . ($query !== [] ? '?' . http_build_query($query) : ''));
    }
}
