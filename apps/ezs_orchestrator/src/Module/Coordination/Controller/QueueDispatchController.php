<?php

declare(strict_types=1);

namespace Ezs\Web\Module\Coordination\Controller;

use App\Entity\JobQueue;
use App\Service\QueueManager;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class QueueDispatchController extends AbstractController
{
    private function denyIfUnauthorized(Request $request): ?JsonResponse
    {
        $expected = trim((string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: ''));
        if ($expected === '') { return $this->json(['ok'=>false,'error'=>'queue_auth_not_configured'],503); }
        $provided = trim((string) $request->headers->get('X-EZS-Queue-Token', ''));
        if ($provided === '' || !hash_equals($expected, $provided)) {
            return $this->json(['ok' => false, 'error' => 'unauthorized'], 401);
        }
        return null;
    }

    #[Route('/api/queue/dispatch', name: 'orchestrator_queue_dispatch', methods: ['POST'])]
    public function dispatch(Request $request, QueueManager $queueManager): JsonResponse
    {
        \App\Service\EzsFifoTrace::log('E2E_DISPATCH_HTTP_RECEIVED_R2',['source'=>'orchestrator']);
        if ($denied = $this->denyIfUnauthorized($request)) { \App\Service\EzsFifoTrace::log('E2E_DISPATCH_REJECT_R2',['source'=>'orchestrator','reason'=>'unauthorized']); return $denied; }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data)) { \App\Service\EzsFifoTrace::log('E2E_DISPATCH_REJECT_R2',['source'=>'orchestrator','reason'=>'invalid_json']); return $this->json(['ok' => false, 'error' => 'invalid_json'], 400); }
        $source = trim((string) ($data['source'] ?? ''));
        $payload = $data['payload'] ?? null;
        if (!in_array($source, ['lab'], true) || !is_array($payload)) {
            \App\Service\EzsFifoTrace::log('E2E_DISPATCH_REJECT_R2',['source'=>'orchestrator','reason'=>'invalid_dispatch_envelope']);
            return $this->json(['ok' => false, 'error' => 'invalid_dispatch_envelope'], 422);
        }
        \App\Service\EzsFifoTrace::log('E2E_DISPATCH_VALIDATED_R2',['source'=>$source,'local_job_id'=>(int)($payload['job_id']??$payload['analysis_job_id']??0),'run_id'=>(int)($payload['run_id']??0)]);
        try {
            $receipt = $queueManager->dispatchWithReceipt($source, $payload);
            $job = $receipt['job'];
            $duplicate = $receipt['deduplicated'] ? $job : null;
        } catch (\Throwable $e) {
            if ($e instanceof \DomainException && $e->getMessage() === \App\Service\ProfileExpertiseAdmission::ERROR) {
                \App\Service\EzsFifoTrace::log('E2E_DISPATCH_REJECT_R2',['source'=>$source,'reason'=>$e->getMessage()]);
                return $this->json(['ok'=>false,'error'=>$e->getMessage()],409);
            }
            \App\Service\EzsFifoTrace::log('E2E_DISPATCH_EXCEPTION_R2',['source'=>$source,'exception'=>get_class($e)]);
            throw $e;
        }
        \App\Service\EzsFifoTrace::log('E2E_DISPATCH_ACK_R2',['source'=>$source,'global_job_id'=>(int)$job->getId(),'local_job_id'=>(int)($payload['job_id']??$payload['analysis_job_id']??0),'state'=>(string)$job->getStatus(),'created'=>$duplicate===null]);
        if ($duplicate === null) { $this->wakeConsumer(); }
        return $this->json([
            'ok' => true,
            'queue_id' => $job->getId(),
            'source' => $job->getSource(),
            'status' => $job->getStatus(),
            'progress' => $job->getProgress(),
            'deduplicated' => $duplicate !== null,
            'created_at' => $job->getCreatedAt()->format(\DateTimeInterface::ATOM),
        ], $duplicate !== null ? 200 : 201);
    }

    // EZS_FIFO_STATE_R1: read the actual Orchestrator register; never admit a job here.
    #[Route('/api/queue/profile-expertise-state', name: 'orchestrator_profile_expertise_state', methods: ['GET'])]
    public function profileExpertiseState(Request $request, \Doctrine\ORM\EntityManagerInterface $entityManager): JsonResponse
    {
        $expected = trim((string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: ''));
        if ($expected === '') return $this->json(['ok'=>false,'error'=>'queue_auth_not_configured'], 503);
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $song = $request->query->getInt('song');
        $run = $request->query->getInt('run');
        $revision = $request->query->getInt('revision');
        if (min($song, $run, $revision) < 1) return $this->json(['ok'=>false,'error'=>'invalid_identity'], 422);
        $state = $this->readProfileExpertiseState($entityManager, $song, $run, $revision);
        return $this->json(['ok'=>true,'state'=>$state], 200, ['Cache-Control'=>'private, no-store']);
    }

    #[Route('/api/queue/profile-expertise-states', name: 'orchestrator_profile_expertise_states', methods: ['POST'])]
    public function profileExpertiseStates(Request $request, \Doctrine\ORM\EntityManagerInterface $entityManager): JsonResponse
    {
        $expected = trim((string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: ''));
        if ($expected === '') return $this->json(['ok'=>false,'error'=>'queue_auth_not_configured'], 503);
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        if (strlen($request->getContent()) > 65536) return $this->json(['ok'=>false,'error'=>'invalid_identities'], 422);
        $body = json_decode($request->getContent(), true);
        $identities = $body['identities'] ?? null;
        if (!is_array($identities) || !array_is_list($identities) || count($identities) > 200) {
            return $this->json(['ok'=>false,'error'=>'invalid_identities'], 422);
        }
        foreach ($identities as $identity) {
            if (!is_array($identity) || !is_int($identity['song'] ?? null) || !is_int($identity['run'] ?? null)
                || !is_int($identity['revision'] ?? null) || min($identity['song'], $identity['run'], $identity['revision']) < 1) {
                return $this->json(['ok'=>false,'error'=>'invalid_identity'], 422);
            }
        }
        // Un seul scan de job_queue pour tout le lot (sinon N requêtes json_extract
        // = plusieurs secondes côté orchestrateur, le catalogue lab tombait en timeout).
        $conn = $entityManager->getConnection();
        $rows = $conn->fetchAllAssociative(<<<'SQL'
SELECT id, status, progress, has_error, attempts, payload
FROM job_queue
WHERE source = 'lab' AND json_extract(payload, '$.job') IN ('profile_gemini','profile_mistral')
AND status IN ('waiting','progressing','cancelling','ended','cancelled')
ORDER BY id
SQL);
        $byIdentity = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload'], true);
            if (!is_array($payload)) continue;
            $song = (int) ($payload['song_id'] ?? 0);
            $run = (int) ($payload['run_id'] ?? 0);
            if ($song < 1 || $run < 1) continue;
            $row['prompt_revision_id'] = (int) ($payload['prompt_revision_id'] ?? 0);
            $byIdentity[$song . ':' . $run][] = $row;
        }
        $states = [];
        foreach ($identities as $identity) {
            $states[] = $this->pickProfileExpertiseState($byIdentity[$identity['song'] . ':' . $identity['run']] ?? [], (int) $identity['revision']);
        }
        return $this->json(['ok'=>true,'states'=>$states], 200, ['Cache-Control'=>'private, no-store']);
    }

    /** Même ordre de priorité que readProfileExpertiseState : actif d'abord, waiting asc, puis ended/cancelled (révision) id desc. */
    private function pickProfileExpertiseState(array $rows, int $revision): ?array
    {
        $rank = static fn (string $s): int => in_array($s, ['progressing', 'cancelling'], true) ? 0 : ($s === 'waiting' ? 1 : 2);
        $pool = [];
        foreach ($rows as $row) {
            $st = (string) $row['status'];
            if ($rank($st) <= 1) { $pool[] = $row; continue; }
            if (($st === 'ended' || $st === 'cancelled') && (int) $row['prompt_revision_id'] === $revision) { $pool[] = $row; }
        }
        if ($pool === []) return null;
        usort($pool, static function (array $a, array $b) use ($rank): int {
            $ra = $rank((string) $a['status']); $rb = $rank((string) $b['status']);
            if ($ra !== $rb) return $ra <=> $rb;
            return $ra <= 1 ? ((int) $a['id'] <=> (int) $b['id']) : ((int) $b['id'] <=> (int) $a['id']);
        });
        $row = $pool[0];
        return [
            'queue_id' => (int) $row['id'], 'status' => (string) $row['status'],
            'progress' => (int) $row['progress'], 'has_error' => (bool) $row['has_error'],
            'attempts' => (int) $row['attempts'], 'prompt_revision_id' => (int) $row['prompt_revision_id'],
        ];
    }

    private function readProfileExpertiseState(\Doctrine\ORM\EntityManagerInterface $entityManager, int $song, int $run, int $revision): ?array
    {
        $row = $entityManager->getConnection()->fetchAssociative(<<<'SQL'
SELECT id, status, progress, has_error, attempts,
       CAST(json_extract(payload, '$.prompt_revision_id') AS INTEGER) AS prompt_revision_id
FROM job_queue
WHERE source = 'lab' AND json_extract(payload, '$.job') IN ('profile_gemini','profile_mistral')
AND CAST(json_extract(payload, '$.song_id') AS INTEGER) = :song
AND CAST(json_extract(payload, '$.run_id') AS INTEGER) = :run
AND status IN ('waiting','progressing','cancelling','ended','cancelled')
AND (status IN ('waiting','progressing','cancelling') OR CAST(json_extract(payload, '$.prompt_revision_id') AS INTEGER) = :revision)
ORDER BY CASE WHEN status IN ('progressing','cancelling') THEN 0 WHEN status = 'waiting' THEN 1 ELSE 2 END,
         CASE WHEN status IN ('waiting','progressing','cancelling') THEN id END ASC,
         id DESC LIMIT 1
SQL, ['song'=>$song,'run'=>$run,'revision'=>$revision]);
        $state = $row === false ? null : [
            'queue_id'=>(int)$row['id'], 'status'=>$row['status'],
            'progress'=>(int)$row['progress'], 'has_error'=>(bool)$row['has_error'],
            'attempts'=>(int)$row['attempts'], 'prompt_revision_id'=>(int)$row['prompt_revision_id'],
        ];
        return $state;
    }

    // Only the owning application may assert that a global job may run.
    /** États des jobs de rapprochement (profile_rapprochement) pour un lot de chansons : song => 'waiting'|'progressing'|null. */
    #[Route('/api/queue/rapprochement-states', name: 'orchestrator_rapprochement_states', methods: ['POST'])]
    public function rapprochementStates(Request $request, \Doctrine\ORM\EntityManagerInterface $entityManager): JsonResponse
    {
        $expected = trim((string) ($_ENV['EZS_QUEUE_INTERNAL_TOKEN'] ?? $_SERVER['EZS_QUEUE_INTERNAL_TOKEN'] ?? getenv('EZS_QUEUE_INTERNAL_TOKEN') ?: ''));
        if ($expected === '') return $this->json(['ok'=>false,'error'=>'queue_auth_not_configured'], 503);
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        if (strlen($request->getContent()) > 65536) return $this->json(['ok'=>false,'error'=>'invalid_songs'], 422);
        $body = json_decode($request->getContent(), true);
        $songs = $body['songs'] ?? null;
        if (!is_array($songs) || !array_is_list($songs) || count($songs) > 500) {
            return $this->json(['ok'=>false,'error'=>'invalid_songs'], 422);
        }
        foreach ($songs as $s) {
            if (!is_int($s) || $s < 1) return $this->json(['ok'=>false,'error'=>'invalid_song'], 422);
        }
        $conn = $entityManager->getConnection();
        $rows = $conn->fetchAllAssociative(<<<'SQL'
SELECT id, status, payload
FROM job_queue
WHERE source = 'lab' AND json_extract(payload, '$.job') = 'profile_rapprochement'
AND status IN ('waiting','progressing','cancelling')
ORDER BY id
SQL);
        $active = [];
        foreach ($rows as $row) {
            $payload = json_decode((string) $row['payload'], true);
            if (!is_array($payload)) continue;
            $song = (int) ($payload['song_id'] ?? 0);
            if ($song < 1) continue;
            $st = (string) $row['status'];
            // progressing > waiting > cancelling
            if (!isset($active[$song]) || ($st === 'progressing') || ($st === 'cancelling' && $active[$song] === 'waiting')) {
                $active[$song] = $st === 'progressing' ? 'progressing' : ($st === 'cancelling' ? 'cancelling' : 'waiting');
            }
        }
        $states = [];
        foreach ($songs as $s) {
            $states[(string) $s] = $active[$s] ?? null;
        }
        return $this->json(['ok'=>true,'states'=>$states], 200, ['Cache-Control'=>'private, no-store']);
    }

    #[Route('/api/queue/{id}/execution-proof', name: 'orchestrator_queue_execution_proof', methods: ['GET'], requirements: ['id' => '\\d+'])]
    public function executionProof(int $id, Request $request, \Doctrine\ORM\EntityManagerInterface $entityManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $entityManager->clear();
        $job = $entityManager->find(JobQueue::class, $id);
        if (!$job instanceof JobQueue) {
            \App\Service\EzsFifoTrace::log('E2E_GO_PROOF_NOT_FOUND',['global_job_id'=>$id]);
            return $this->json(['ok'=>false,'error'=>'global_job_not_found'],404);
        }
        $payload = $job->getPayload();
        if (!is_array($payload)) { $payload = []; }
        $proof = [
            'queue_id'=>$job->getId(), 'source'=>$job->getSource(),
            'status'=>$job->getStatus(), 'job'=>(string)($payload['job']??''),
            'analysis_job_id'=>(int)($payload['analysis_job_id']??0),
            'job_id'=>(int)($payload['job_id']??0),
            'run_id'=>(int)($payload['run_id']??0),
            'attempts'=>$job->getAttempts(),
            'waiting_cancel_authorized'=>$job->getStatus() === JobQueue::STATUS_CANCELLED && $job->getAttempts() === 0 && $job->getWorkerPid() === null && $job->getErrorMessage() === \App\Service\QueueWaitingCancellation::PENDING,
            'recovery_authorized'=>$job->getStatus() === JobQueue::STATUS_CANCELLING
                && \App\Service\QueueCancellationRecovery::authorizedForJob(dirname(__DIR__, 6), $job),
            'prompt_revision_id'=>(int)($payload['prompt_revision_id']??0),
            'scientific_run_id'=>(int)($payload['scientific_run_id']??0),
            'song_id'=>(int)($payload['song_id']??0),
        ];
        \App\Service\EzsFifoTrace::log('E2E_GO_PROOF',['global_job_id'=>$id,'source'=>$proof['source'],'status'=>$proof['status'],'local_job_id'=>$proof['analysis_job_id']]);
        return $this->json(['ok'=>true,'proof'=>$proof]);
    }

    /**
     * État de la pause volontaire de la FIFO — lisible par TOUTES les applis de la plateforme
     * (bandeau d'alerte). Le même état se lit en direct via App\Service\QueueBarrierPaths::readVoluntaryPause().
     */
    #[Route('/api/queue/voluntary-pause', name: 'orchestrator_queue_voluntary_pause_state', methods: ['GET'])]
    public function voluntaryPauseState(QueueManager $queueManager): JsonResponse
    {
        $state = $queueManager->voluntaryPauseState();
        return $this->json(['ok' => true, 'paused' => $state !== null, 'pause' => $state]);
    }

    /**
     * État combiné des alertes file de traitement (pause volontaire + barrière KO), pour le
     * polling du badge d'alerte dans l'entête. Lecture seule, sans auth (état public local).
     */
    #[Route('/api/queue/alert-state', name: 'orchestrator_queue_alert_state', methods: ['GET'])]
    public function alertState(): JsonResponse
    {
        $root = dirname(__DIR__, 6);
        $koPath = \App\Service\QueueBarrierPaths::pause($root);
        $koRaw = is_file($koPath) ? @file_get_contents($koPath) : false;
        $ko = is_string($koRaw) ? json_decode($koRaw, true) : null;
        $ko = is_array($ko) && ($ko['schema'] ?? null) === 'ezs.queue.pause_on_ko.v1' && is_int($ko['global_job_id'] ?? null) && $ko['global_job_id'] > 0
            ? $ko : null;
        return $this->json([
            'ok' => true,
            'voluntary' => \App\Service\QueueBarrierPaths::readVoluntaryPause($root),
            'ko' => $ko,
        ]);
    }

    /** Pause volontaire : barrière persistante + jobs en cours suspendus ('paused'). */
    #[Route('/api/queue/voluntary-pause', name: 'orchestrator_queue_voluntary_pause', methods: ['POST'])]
    public function voluntaryPause(Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $reason = trim((string) ($request->request->get('reason') ?? 'pause volontaire'));
        $source = trim((string) ($request->request->get('source') ?? 'manual'));
        if (!in_array($source, ['manual', 'ezs_stop'], true)) { $source = 'manual'; }
        return $this->json(['ok' => true, 'result' => $queueManager->pauseVoluntary($reason !== '' ? $reason : 'pause volontaire', $source)]);
    }

    /** Reprise : lève la barrière (source optionnelle) et relance auto les jobs 'paused'. */
    #[Route('/api/queue/voluntary-resume', name: 'orchestrator_queue_voluntary_resume', methods: ['POST'])]
    public function voluntaryResume(Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $source = trim((string) ($request->request->get('source') ?? ''));
        return $this->json(['ok' => true, 'result' => $queueManager->resumeVoluntary($source !== '' ? $source : null)]);
    }

    #[Route('/api/queue/claim', name: 'orchestrator_queue_claim', methods: ['POST'])]
    public function claim(Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $job = $queueManager->claimNextWaiting();
        if ($job === null) { return $this->json(['ok' => true, 'job' => null]); }
        return $this->json([
            'ok' => true,
            'job' => [
                'id' => $job->getId(),
                'source' => $job->getSource(),
                'status' => $job->getStatus(),
                'progress' => $job->getProgress(),
                'attempts' => $job->getAttempts(),
                'worker_pid' => $job->getWorkerPid(),
                'payload' => $job->getPayload(),
                'created_at' => $job->getCreatedAt()->format(\DateTimeInterface::ATOM),
            ],
        ]);
    }
    #[Route('/api/queue/{id}/attach-pid', name: 'orchestrator_queue_attach_pid', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function attachPid(int $id, Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $data = json_decode($request->getContent(), true);
        $pid = is_array($data) && isset($data['pid']) && is_numeric($data['pid']) ? (int) $data['pid'] : 0;
        if ($pid <= 0) { return $this->json(['ok' => false, 'error' => 'invalid_worker_pid'], 422); }
        $job = $queueManager->attachWorkerPid($id, $pid);
        if ($job === null) { return $this->json(['ok' => false, 'error' => 'job_not_found'], 404); }
        return $this->json(['ok' => true, 'queue_id' => $job->getId(), 'status' => $job->getStatus(), 'worker_pid' => $job->getWorkerPid()]);
    }

    #[Route('/api/queue/{id}/progress', name: 'orchestrator_queue_progress', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function progress(int $id, Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $data = json_decode($request->getContent(), true);
        if (!is_array($data) || !isset($data['progress']) || !is_numeric($data['progress'])) { return $this->json(['ok' => false, 'error' => 'invalid_progress_payload'], 422); }
        $job = $queueManager->updateProgress($id, (int) $data['progress']);
        if ($job === null) { return $this->json(['ok' => false, 'error' => 'job_not_found'], 404); }
        return $this->json(['ok' => true, 'queue_id' => $job->getId(), 'status' => $job->getStatus(), 'progress' => $job->getProgress(), 'cancelling' => $job->getStatus() === JobQueue::STATUS_CANCELLING]);
    }

    #[Route('/api/queue/{id}/complete', name: 'orchestrator_queue_complete', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function complete(int $id, Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $job = $queueManager->markEnded($id, false, null);
        if ($job === null) { return $this->json(['ok' => false, 'error' => 'job_not_found'], 404); }
        return $this->json(['ok' => true, 'queue_id' => $job->getId(), 'status' => $job->getStatus(), 'progress' => $job->getProgress(), 'has_error' => $job->hasError()]);
    }

    #[Route('/api/queue/{id}/fail', name: 'orchestrator_queue_fail', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function fail(int $id, Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $data = json_decode($request->getContent(), true);
        $errorMessage = is_array($data) && isset($data['error']) ? trim((string) $data['error']) : null;
        if ($errorMessage === '') { $errorMessage = null; }
        $job = $queueManager->markEnded($id, true, $errorMessage);
        if ($job === null) { return $this->json(['ok' => false, 'error' => 'job_not_found'], 404); }
        return $this->json(['ok' => true, 'queue_id' => $job->getId(), 'status' => $job->getStatus(), 'progress' => $job->getProgress(), 'has_error' => $job->hasError(), 'error_message' => $job->getErrorMessage()]);
    }

    #[Route('/api/queue/{id}/cancel', name: 'orchestrator_queue_cancel', methods: ['POST'], requirements: ['id' => '\d+'])]
    public function cancel(int $id, Request $request, QueueManager $queueManager): JsonResponse
    {
        if ($denied = $this->denyIfUnauthorized($request)) { return $denied; }
        $job = $queueManager->requestCancel($id);
        if ($job === null) { return $this->json(['ok' => false, 'error' => 'job_not_found'], 404); }
        return $this->json(['ok' => true, 'queue_id' => $job->getId(), 'status' => $job->getStatus(), 'progress' => $job->getProgress(), 'has_error' => $job->hasError(), 'error_message' => $job->getErrorMessage()]);
    }

    private function wakeConsumer(): void
    {
        if ($this->getParameter('kernel.environment') === 'test' || ($_ENV['APP_ENV'] ?? $_SERVER['APP_ENV'] ?? '') === 'test') { return; }
        $platformRoot = str_replace('/', '\\', dirname(__DIR__, 6));
        $php = \Shared\Runtime\PhpCli::resolve();
        $cmd = sprintf('cmd /c "cd /d %s && set APP_ID=orchestrator && start "" /B "%s" bin\\console orchestrator:queue:consume --drain"', $platformRoot, $php);
        $handle = @popen($cmd, 'r');
        if (is_resource($handle)) { @pclose($handle); }
    }
}