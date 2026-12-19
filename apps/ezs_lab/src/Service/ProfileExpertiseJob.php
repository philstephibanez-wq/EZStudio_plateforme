<?php

declare(strict_types=1);

namespace EZSLab\Service;

use App\Service\OrchestratorQueueClient;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Process\Process;

/**
 * Expertise PROFILE via le moteur déclaratif « gemini » (contrat
 * contracts/engines/gemini.v1.json), admis par la FIFO Orchestrator.
 * Le moteur est exécuté in-process via GeminiExpertiseClient ; le JSONL produit
 * est validé par validate_expertise.py puis persisté et réconcilié localement.
 */
#[AsCommand(name: 'lab:profile:expertise-job', description: 'Exécuter une expertise Gemini admise par la FIFO')]
final class ProfileExpertiseJob extends Command
{
    public const KIND = 'profile_gemini';

    /** Vocabulaire fini des diagnostics (EZS_PROFILE_FIFO_R2_DIAG). */
    private const STAGES = ['unknown', 'identity', 'prompt', 'api', 'parse', 'validate', 'persist', 'reconcile'];
    private const CODES = ['run_unavailable', 'song_unavailable', 'revision_mismatch', 'prompt_hash_mismatch',
        'api_key_missing', 'http_400', 'http_401', 'http_403', 'http_404', 'http_429', 'http_500', 'http_502',
        'http_503', 'http_504', 'api_error', 'curl_error', 'empty_text', 'json_decode', 'timeout',
        'invalid_jsonl', 'persistence_failed', 'python_missing', 'python_exit'];

    public function __construct(
        private readonly Database $db,
        private readonly OrchestratorQueueClient $queue,
        private readonly GeminiExpertiseClient $gemini,
        private readonly ProfileComparisonService $comparison,
    ) {
        parent::__construct();
    }

    public function enqueue(int $song, int $run, int $revision, bool $force = false): array
    {
        if (!$force && $this->result($song, $run, $revision) !== null) {
            return ['queue_id' => null, 'status' => 'done'];
        }
        return $this->queue->dispatch('lab', [
            'job' => self::KIND, 'category' => 'Expertise',
            'song_id' => $song, 'run_id' => $run, 'prompt_revision_id' => $revision,
            'force' => $force,
        ]);
    }

    public function candidates(?int $song = null, ?int $run = null, bool $requireMetadata = true): array
    {
        // Consultation (requireMetadata=false) stays independent of title/artist:
        // missing metadata must not block FIFO state or stored reports. Admission keeps both.
        $metadataFilter = $requireMetadata ? "AND trim(s.title) <> '' AND trim(s.artist) <> ''" : '';
        $stmt = $this->db->pdo()->prepare(<<<SQL
            SELECT s.id AS song, s.title, s.artist, MAX(r.id) AS run, p.revision_id AS revision
            FROM songs s
            JOIN songs origin ON origin.audio_sha256 = s.audio_sha256
            JOIN scientific_runs r ON r.song_id = origin.id AND r.item = 'profile' AND r.state = 'done'
            JOIN profile_expertise_prompt_active p ON p.id = 1
            WHERE 1=1 $metadataFilter
              AND ((? IS NULL AND s.id = (SELECT MAX(id) FROM songs WHERE audio_sha256 = s.audio_sha256)) OR s.id = ?)
              AND (? IS NULL OR r.id = ?)
            GROUP BY s.id, p.revision_id
            ORDER BY s.title COLLATE NOCASE, s.artist COLLATE NOCASE, s.id
            SQL);
        $stmt->execute([$song, $song, $run, $run]);
        return $stmt->fetchAll();
    }

    /**
     * Chansons ayant un run PROFILE terminé mais des métadonnées incomplètes (titre ou
     * interprète vide) : l'expertise est BLOQUÉE pour celles-ci (règle utilisateur).
     * Utilisé pour refuser la campagne « tout expertiser » si au moins une est bloquée.
     *
     * @return list<array{song: int, title: string, artist: string}>
     */
    public function blockedCandidates(): array
    {
        $stmt = $this->db->pdo()->prepare(<<<'SQL'
            SELECT s.id AS song, s.title, s.artist
            FROM songs s
            JOIN songs origin ON origin.audio_sha256 = s.audio_sha256
            JOIN scientific_runs r ON r.song_id = origin.id AND r.item = 'profile' AND r.state = 'done'
            WHERE s.id = (SELECT MAX(id) FROM songs WHERE audio_sha256 = s.audio_sha256)
              AND (trim(s.title) = '' OR trim(s.artist) = '')
            GROUP BY s.id
            ORDER BY s.title COLLATE NOCASE, s.artist COLLATE NOCASE, s.id
            SQL);
        $stmt->execute();

        return array_map(
            static fn (array $r): array => ['song' => (int) $r['song'], 'title' => (string) $r['title'], 'artist' => (string) $r['artist']],
            $stmt->fetchAll(\PDO::FETCH_ASSOC)
        );
    }

    /** Only current catalogue candidates; job state and documentary availability remain separate. */
    public function catalogueQueueStates(): array
    {
        $identities = [];
        foreach ($this->candidates() as $row) {
            $identities[] = ['song'=>(int)$row['song'], 'run'=>(int)$row['run'], 'revision'=>(int)$row['revision']];
        }
        // Appel inter-sites synchrone au rendu du catalogue : on ne le refait pas à chaque
        // page (cache fichier 5 s, lecture de statut uniquement — aucune persistance BDD).
        $cacheFile = dirname(__DIR__, 4) . '/var/cache/ezs_lab/expertise_states_catalogue.json';
        $now = microtime(true);
        $cached = is_file($cacheFile) ? json_decode((string) @file_get_contents($cacheFile), true) : null;
        if (is_array($cached) && ($now - (float) ($cached['at'] ?? 0)) < 5.0 && is_array($cached['states'] ?? null)) {
            return $cached['states'];
        }
        $states = $this->queue->profileExpertiseStates($identities);
        $out = [];
        $persist = $this->db->pdo()->prepare(
            'SELECT prompt_revision_id, source_run_id FROM profile_gemini_results WHERE song_id=? AND source_run_id=? AND prompt_revision_id=? AND jsonl<>\'\' ORDER BY rowid DESC LIMIT 1'
        );
        // Repli : dernière expertise persistée pour la chanson, quel que soit le run
        // d'analyse (analyse et expertise sont strictement indépendantes — aucun
        // nouvel appel API, lecture BDD seule).
        $persistAny = $this->db->pdo()->prepare(
            'SELECT prompt_revision_id, source_run_id FROM profile_gemini_results WHERE song_id=? AND jsonl<>\'\' ORDER BY rowid DESC LIMIT 1'
        );
        foreach ($identities as $index => $identity) {
            $state = $states[$index];
            // Comme pour l'analyse (run persisté) : sans job FIFO actif, l'état affiché
            // tombe sur la dernière expertise persistée en BDD pour ce run + cette révision.
            if (($state === null || ($state['status'] ?? '') === '') && $persist !== false) {
                $persist->execute([$identity['song'], $identity['run'], $identity['revision']]);
                $row = $persist->fetch(\PDO::FETCH_ASSOC);
                if ($row !== false) {
                    $state = ['status' => 'ended', 'has_error' => false, 'queue_id' => null,
                        'progress' => 100, 'attempts' => null,
                        'prompt_revision_id' => (int) $row['prompt_revision_id'], 'persisted' => true,
                        'run' => (int) $row['source_run_id']];
                } elseif ($persistAny !== false) {
                    $persistAny->execute([$identity['song']]);
                    $rowAny = $persistAny->fetch(\PDO::FETCH_ASSOC);
                    if ($rowAny !== false) {
                        $state = ['status' => 'ended', 'has_error' => false, 'queue_id' => null,
                            'progress' => 100, 'attempts' => null,
                            'prompt_revision_id' => (int) $rowAny['prompt_revision_id'], 'persisted' => true,
                            'run' => (int) $rowAny['source_run_id']];
                    }
                }
            }
            $out[$identity['song']] = ['identity'=>$identity, 'state'=>$state];
        }
        @file_put_contents($cacheFile, json_encode(['at' => $now, 'states' => $out], JSON_UNESCAPED_UNICODE));
        return $out;
    }

    public function currentQueueState(int $song, int $run, int $revision): ?array
    {
        return $this->queue->profileExpertiseState($song, $run, $revision);
    }

    /**
     * Annulation d'une expertise en attente/en cours : passe par l'API cancel de
     * l'Orchestrator (seule autorité pour les jobs orchestrator-owned, fence SQLite).
     */
    public function cancel(int $song, int $run, int $revision): array
    {
        // Le lien song/run -> queue_id se lit via l'état FIFO (le job global est l'autorité).
        $state = $this->queue->profileExpertiseState($song, $run, $revision);
        $status = (string) ($state["status"] ?? "");
        if ($state === null || !in_array($status, ["waiting", "progressing", "cancelling"], true)) {
            throw new \DomainException("expertise_job_not_active");
        }
        $queueId = (int) ($state["queue_id"] ?? 0);
        if ($queueId <= 0) {
            throw new \RuntimeException("profile_cancel_global_queue_id_unresolved");
        }
        $this->queue->cancel($queueId);
        return ["queue_id" => $queueId, "status" => $status];
    }

    /**
     * Réconciliation : le job global a disparu de l'Orchestrator (supprimé) alors que
     * le job local est encore actif — on le termine localement pour ne pas rester
     * bloqué « en cours ». Le fence global est retiré le temps de la transaction.
     */
    public function reconcileVanishedGlobalJob(int $song, int $run): bool
    {
        $stmt = $this->db->pdo()->prepare(
            "SELECT id FROM analysis_jobs
             WHERE song_id=? AND dispatch_owner='orchestrator'
               AND status IN ('queued','running','cancelling') ORDER BY id DESC LIMIT 1"
        );
        $stmt->execute([$song]);
        $id = (int) $stmt->fetchColumn();
        if ($id <= 0) {
            return false;
        }
        $pdo = $this->db->pdo();
        $now = gmdate('c');
        $pdo->beginTransaction();
        try {
            $this->db->dropGlobalQueueFenceTriggers();
            $n = $pdo->prepare(
                "UPDATE analysis_jobs
                 SET status='cancelled', progress=0, error='global_job_vanished', updated_at=?
                 WHERE id=? AND status IN ('queued','running','cancelling')"
            );
            $n->execute([$now, $id]);
            $pdo->commit();
        } catch (\Throwable) {
            $pdo->rollBack();
            return false;
        }
        return true;
    }

    public function status(int $id, int $song, int $run, int $revision): array
    {
        $proof = $this->queue->executionProof($id);
        if (($proof['source'] ?? null) !== 'lab' || ($proof['job'] ?? null) !== self::KIND
            || (int) ($proof['song_id'] ?? 0) !== $song || (int) ($proof['run_id'] ?? 0) !== $run
            || (int) ($proof['prompt_revision_id'] ?? 0) !== $revision) {
            throw new \DomainException('Job d’expertise incompatible.');
        }
        return $proof;
    }

    public function result(int $song, int $run, int $revision): ?array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT jsonl FROM profile_gemini_results WHERE song_id=? AND source_run_id=? AND prompt_revision_id=?'
        );
        $stmt->execute([$song, $run, $revision]);
        $jsonl = $stmt->fetchColumn();
        if ($jsonl === false) return null;
        $data = ['run' => $run, 'prompt_revision' => $revision, 'jsonl' => $jsonl];
        $exists = $this->db->pdo()->query("SELECT 1 FROM sqlite_master WHERE type='table' AND name='profile_reconciliations_v4'")->fetchColumn();
        if ($exists) {
            $rawConfig = file_get_contents(dirname(__DIR__, 4).'/shared/config/profile/qualification.json');
            if ($rawConfig === false) throw new \RuntimeException('PROFILE configuration missing');
            $profileConfig = json_decode($rawConfig, true, 512, JSON_THROW_ON_ERROR);
            $qualificationRevision = $profileConfig['revision'].'+'.hash('sha256', str_replace("\r\n", "\n", $rawConfig));
            $report = $this->db->pdo()->prepare('SELECT report_json FROM profile_reconciliations_v4 WHERE song_id=? AND source_run_id=? AND prompt_revision_id=? AND reference_sha256=? AND qualification_revision=? ORDER BY created_at DESC, rowid DESC LIMIT 1');
            $report->execute([$song, $run, $revision, hash('sha256', $jsonl), $qualificationRevision]);
            $stored = $report->fetchColumn();
            if ($stored !== false) $data['reconciliation'] = json_decode($stored, true, 512, JSON_THROW_ON_ERROR);
        }
        return $data;
    }

    private function python(): string
    {
        $p = getenv('EZS_LAB_PYTHON') ?: ($_SERVER['EZS_LAB_PYTHON'] ?? $_ENV['EZS_LAB_PYTHON'] ?? '');
        if ($p !== '' && is_file($p)) return $p;
        $win = 'H:/Python/pythoncore-3.14-64/python.exe';
        if (is_file($win)) return $win;
        return 'python';
    }

    private function validateExpertise(string $raw): array
    {
        try {
            $root = dirname(__DIR__, 2);
            $validation = new Process([$this->python(), '-X', 'utf8', '-B', $root.'/scripts/profile_reconciliation/validate_expertise.py'], $root, ['PYTHONIOENCODING'=>'utf-8']);
            $validation->setInput($raw);
            $validation->setTimeout(30);
            $validation->run();
            $data = json_decode($validation->getOutput(), true);
            if ($validation->isSuccessful() && ($data['ok'] ?? false) === true) return ['ok'=>true, 'errors'=>[]];
            if ($validation->getExitCode() === 2 && ($data['ok'] ?? null) === false && is_array($data['errors'] ?? null)) return ['ok'=>false, 'errors'=>$data['errors']];
        } catch (\Throwable) {
            // Fail closed; raw response is saved in the local rejection journal.
        }
        return ['ok'=>false, 'errors'=>['Validateur JSONL indisponible.']];
    }

    private function persistExpertise(int $song, int $run, int $revision, string $raw, bool $force = false): void
    {
        // force=1 (case « nouvel appel API ») : le nouveau rapport remplace l'ancien.
        $conflict = $force ? 'DO UPDATE SET jsonl = excluded.jsonl' : 'DO NOTHING';
        $stmt = $this->db->pdo()->prepare(
            "INSERT INTO profile_gemini_results (song_id, source_run_id, prompt_revision_id, jsonl) VALUES (?, ?, ?, ?)
             ON CONFLICT(song_id, source_run_id, prompt_revision_id) $conflict"
        );
        $stmt->execute([$song, $run, $revision, $raw]);
    }

    private function rejectExpertise(int $job, int $song, int $run, int $revision, string $raw, array $errors): void
    {
        $stmt = $this->db->pdo()->prepare(
            'INSERT INTO profile_expertise_rejections(job_id,song_id,source_run_id,prompt_revision_id,raw_response,errors_json,created_at)
             VALUES(?,?,?,?,?,?,?) ON CONFLICT(job_id) DO NOTHING'
        );
        $stmt->execute([$job, $song, $run, $revision, $raw, json_encode($errors, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE), gmdate('c')]);
    }

    private function readRejection(int $job, int $song, int $run, int $revision): ?string
    {
        $stmt = $this->db->pdo()->prepare('SELECT raw_response FROM profile_expertise_rejections WHERE job_id=? AND song_id=? AND source_run_id=? AND prompt_revision_id=?');
        $stmt->execute([$job, $song, $run, $revision]);
        $raw = $stmt->fetchColumn();
        return is_string($raw) ? $raw : null;
    }

    public function rejectionDetails(int $job, int $song, int $run, int $revision): array
    {
        $stmt = $this->db->pdo()->prepare('SELECT errors_json FROM profile_expertise_rejections WHERE job_id=? AND song_id=? AND source_run_id=? AND prompt_revision_id=?');
        $stmt->execute([$job, $song, $run, $revision]);
        $raw = $stmt->fetchColumn();
        if (!is_string($raw)) return [];
        $data = json_decode($raw, true);
        return is_array($data) ? array_values(array_filter($data, 'is_string')) : [];
    }

    private static function acceptedReport(?array $data): bool
    {
        $report = $data['reconciliation'] ?? null;
        if (!is_array($report) || ($report['schema'] ?? null) !== 'ezstudio.profile.reconciliation.v2' || ($report['errors'] ?? null) !== [] || !is_array($report['rows'] ?? null)) return false;
        $required = array_fill_keys(['1a','1b','1c','2','3','4','5','6','7','8','9'], true);
        $seen = [];
        foreach ($report['rows'] as $row) {
            $item = $row['item_id'] ?? null;
            if (!is_string($item) || isset($seen[$item])) return false;
            $seen[$item] = true;
            if ($item === '1') {
                if (($row['state'] ?? null) === 'invalid') return false;
                continue;
            }
            if (!isset($required[$item]) || in_array($row['state'] ?? 'invalid', ['invalid','missing'], true) || !is_array($row['reference'] ?? null) || ($row['reference']['item_id'] ?? null) !== $item) return false;
            unset($required[$item]);
        }
        return $required === [];
    }

    public function latestValidResult(int $song, int $run, int $activeRevision): ?array
    {
        $active = $this->result($song, $run, $activeRevision);
        if (self::acceptedReport($active)) return $active;
        $stmt = $this->db->pdo()->prepare('SELECT prompt_revision_id FROM profile_gemini_results WHERE song_id=? AND source_run_id=? AND prompt_revision_id<>? ORDER BY prompt_revision_id DESC');
        $stmt->execute([$song, $run, $activeRevision]);
        foreach ($stmt->fetchAll(\PDO::FETCH_COLUMN) as $revision) {
            $data = $this->result($song, $run, (int) $revision);
            if (self::acceptedReport($data)) {
                $data['active_prompt_revision'] = $activeRevision;
                $data['fallback'] = true;
                return $data;
            }
        }
        // Analyse et expertise sont strictement indépendantes : repli cross-run sur la
        // dernière expertise persistée de la chanson, quel que soit le run d'analyse.
        $cross = $this->db->pdo()->prepare(
            'SELECT source_run_id, prompt_revision_id FROM profile_gemini_results WHERE song_id=? AND jsonl<>\'\' ORDER BY rowid DESC'
        );
        $cross->execute([$song]);
        foreach ($cross->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $data = $this->result($song, (int) $row['source_run_id'], (int) $row['prompt_revision_id']);
            if (self::acceptedReport($data)) {
                $data['active_prompt_revision'] = $activeRevision;
                $data['fallback'] = true;
                $data['fallback_run'] = (int) $row['source_run_id'];
                return $data;
            }
        }
        return $active; // no accepted history: keep the original diagnostics visible
    }

    /** Toutes les expertises persistées de la chanson (tous runs), de la plus récente à la plus ancienne. */
    public function allValidResultsForSong(int $song): array
    {
        $stmt = $this->db->pdo()->prepare(
            'SELECT source_run_id, prompt_revision_id FROM profile_gemini_results WHERE song_id=? AND jsonl<>\'\' ORDER BY rowid DESC'
        );
        $stmt->execute([$song]);
        $out = [];
        foreach ($stmt->fetchAll(\PDO::FETCH_ASSOC) as $row) {
            $data = $this->result($song, (int) $row['source_run_id'], (int) $row['prompt_revision_id']);
            if (self::acceptedReport($data)) {
                $out[] = $data;
            }
        }
        return $out;
    }

    private function reconcileLocal(int $song, int $run, int $revision, OutputInterface $output): int
    {
        $python = $this->python();
        $root = dirname(__DIR__, 4);
        $process = new Process([$python, '-X', 'utf8', '-B', $root.'/apps/ezs_lab/scripts/profile_reconciliation/reconcile_profile.py', '--root', $root, '--apply', '--only', (string) $song, (string) $run, (string) $revision], $root);
        $process->setTimeout(120);
        try { $process->run(); } catch (\Throwable $error) { $output->writeln('EZS_LOCAL_RECONCILIATION_FAILED'); return Command::FAILURE; }
        if (!$process->isSuccessful()) { $output->writeln('EZS_LOCAL_RECONCILIATION_FAILED'); return Command::FAILURE; }
        $output->writeln('EZS_LOCAL_RECONCILIATION_OK');
        return Command::SUCCESS;
    }

    protected function configure(): void
    {
        foreach (['queue', 'song', 'run', 'revision'] as $argument) {
            $this->addArgument($argument, InputArgument::REQUIRED);
        }
        $this->addArgument('force', InputArgument::OPTIONAL, 'Forcer un nouvel appel API (écrase le résultat)', '0');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        [$id, $song, $run, $revision] = array_map(
            static fn (string $key): int => (int) $input->getArgument($key),
            ['queue', 'song', 'run', 'revision'],
        );
        $force = (int) $input->getArgument('force') === 1;
        if (min($id, $song, $run, $revision) < 1 || (int) getenv('ORCHESTRATOR_JOB_ID') !== $id
            || $this->status($id, $song, $run, $revision)['status'] !== 'progressing') {
            return Command::FAILURE;
        }
        // force=1 (« nouvel appel API ») = relance à 100 % depuis le début :
        // aucun replay du résultat persisté, l'appel API est systématique.
        if (!$force && $this->result($song, $run, $revision) !== null) {
            return $this->reconcileLocal($song, $run, $revision, $output);
        }

        $platform = dirname(__DIR__, 4);
        require_once $platform.'/shared/src/Quota/AttemptLedger.php';
        $ctx = \Shared\Quota\AttemptLedger::begin($platform, \Shared\Quota\AttemptLedger::isTest(), $id, $song, $run, $revision);
        $outcome = 'failed'; $reason = 'worker_exception'; $stderr = '';
        $stage = 'unknown'; $code = 'unexpected';
        try {
            $stage = 'identity';
            $songRow = $this->db->pdo()->prepare('SELECT title, artist, audio_sha256, audio_fingerprint FROM songs WHERE id=?');
            $songRow->execute([$song]);
            $s = $songRow->fetch(\PDO::FETCH_ASSOC);
            if (!$s || trim((string) $s['title']) === '' || trim((string) $s['artist']) === '') {
                $code = 'song_unavailable';
                $output->writeln("EZS_PROFILE_DIAG job=$id song=$song run=$run revision=$revision stage=$stage code=$code");
                $output->writeln('QUEUE_ERROR ProfileExpertise: profile_'.$stage.'_'.$code);
                return Command::FAILURE;
            }
            $runRow = $this->db->pdo()->prepare("SELECT 1 FROM scientific_runs WHERE id=? AND item='profile' AND state='done'");
            $runRow->execute([$run]);
            if (!$runRow->fetchColumn()) {
                $code = 'run_unavailable';
                $stage = 'identity';
                $output->writeln("EZS_PROFILE_DIAG job=$id song=$song run=$run revision=$revision stage=$stage code=$code");
                $output->writeln('QUEUE_ERROR ProfileExpertise: profile_'.$stage.'_'.$code);
                return Command::FAILURE;
            }

            $stage = 'prompt';
            $promptRow = $this->db->pdo()->prepare('SELECT content, sha256 FROM profile_expertise_prompt_revision WHERE id=?');
            $promptRow->execute([$revision]);
            $prompt = $promptRow->fetch(\PDO::FETCH_ASSOC);
            if (!$prompt || !hash_equals((string) $prompt['sha256'], hash('sha256', (string) $prompt['content']))) {
                $code = $prompt ? 'prompt_hash_mismatch' : 'revision_mismatch';
                $output->writeln("EZS_PROFILE_DIAG job=$id song=$song run=$run revision=$revision stage=$stage code=$code");
                $output->writeln('QUEUE_ERROR ProfileExpertise: profile_'.$stage.'_'.$code);
                return Command::FAILURE;
            }

            // Relance = 100 % depuis le début : AUCUN replay de la réponse rejetée,
            // nouvel appel API systématique (le rejet reste consultable dans profile_expertise_rejections).

            $stage = 'api';
            $keyLen = strlen($this->gemini->apiKey());
            @file_put_contents(dirname(__DIR__, 4) . '/var/log/ezs_lab/expertise_gemini_trace.jsonl',
                json_encode(['ts' => gmdate('c'), 'job' => $id, 'song' => $song, 'run' => $run, 'stage' => $stage, 'keylen' => $keyLen], JSON_UNESCAPED_UNICODE) . "\n",
                FILE_APPEND);
            if ($keyLen === 0) {
                $code = 'api_key_missing';
                $output->writeln("EZS_PROFILE_DIAG job=$id song=$song run=$run revision=$revision stage=$stage code=$code keylen=0");
                $output->writeln('QUEUE_ERROR ProfileExpertise: profile_'.$stage.'_'.$code);
                $reason = $code;
                return Command::FAILURE;
            }
            try {
                // Source déclarée dans le contrat (request.system_instruction_source) : le systemInstruction
            // envoyé à l API est le contenu de la révision de prompt active (#16 = prompt original).
            $sys = null;
            $src = $this->gemini->contract()['request']['system_instruction_source'] ?? null;
            if (is_array($src) && ($src['type'] ?? '') === 'prompt_revision' && $prompt) {
                $sys = (string) ($prompt[($src['field'] ?? 'content')] ?? '');
            }
            // Ancres catalogue (moteur gemini_sf) : sha256 (UID interne) + empreinte Acoustid.
            $bundle = $this->gemini->document((string) $s['title'], (string) $s['artist'], '', null, $sys !== '' ? $sys : null, (string) ($s['audio_sha256'] ?? ''), $s['audio_fingerprint'] ?? null);
            } catch (\RuntimeException $e) {
                $msg = $e->getMessage();
                if (preg_match('/HTTP (\d{3})/', $msg, $m) && in_array('http_'.$m[1], self::CODES, true)) {
                    $code = 'http_'.$m[1];
                } elseif (str_contains($msg, 'cURL')) {
                    $code = 'curl_error';
                } else {
                    $code = 'api_error';
                }
                $stderr = $msg;
                $reason = $code;
                $outcome = $code === 'http_429' ? 'saturated' : 'failed';
                $output->writeln("EZS_PROFILE_DIAG job=$id song=$song run=$run revision=$revision stage=$stage code=$code keylen=$keyLen");
                $output->writeln('QUEUE_ERROR ProfileExpertise: profile_'.$stage.'_'.$code);
                $output->writeln('EZS_GEMINI_EXPERTISE_FAILED');
                return Command::FAILURE;
            }
            $this->gemini->recordConsumption($bundle['model'], (string) $s['title'], (string) $s['artist'], $bundle['usage']);
            // Télémétrie AttemptLedger : usage Gemini (input/output/total + modèle).
            $stderr = 'EZS_USAGE_R2 ' . json_encode([
                'model' => $bundle['model'],
                'input_tokens' => $bundle['usage']['prompt_tokens'],
                'output_tokens' => $bundle['usage']['candidates_tokens'] + $bundle['usage']['thoughts_tokens'],
                'total_tokens' => $bundle['usage']['total_tokens'],
            ], JSON_UNESCAPED_UNICODE) . "\n";

            $stage = 'parse';
            $jsonl = $this->gemini->gridToJsonl($bundle['items'], [
                'titre' => (string) $s['title'],
                'interprete' => (string) $s['artist'],
                'duree' => null,
            ]);
            if (trim($jsonl) === '') {
                $code = 'empty_text';
                $output->writeln("EZS_PROFILE_DIAG job=$id song=$song run=$run revision=$revision stage=$stage code=$code");
                $output->writeln('QUEUE_ERROR ProfileExpertise: profile_'.$stage.'_'.$code);
                return Command::FAILURE;
            }

            $stage = 'validate';
            $validation = $this->validateExpertise($jsonl);
            if (!$validation['ok']) {
                $code = 'invalid_jsonl';
                $reason = $code;
                $this->rejectExpertise($id, $song, $run, $revision, $jsonl, $validation['errors']);
                $output->writeln('QUEUE_ERROR ProfileExpertise: profile_result_invalid_jsonl');
                return Command::FAILURE;
            }

            $stage = 'persist';
            $reason = 'persistence_failed';
            $this->persistExpertise($song, $run, $revision, $jsonl, $force);
            // Chaînage automatique expertise -> rapprochement en JOB SÉPARÉ (FIFO) :
            // le moteur de comparaison reste indépendant, on dispatch simplement un job
            // 'profile_rapprochement' (best effort : un échec ici ne doit pas écraser le
            // succès de l'expertise persistée).
            try {
                $this->queue->dispatch('lab', [
                    'job' => 'profile_rapprochement', 'category' => 'Rapprochement',
                    'song_id' => $song, 'run_id' => $run, 'expertise_run_id' => $run,
                ]);
                $output->writeln('EZS_AUTO_COMPARISON_QUEUED');
            } catch (\Throwable $e) {
                $output->writeln('EZS_AUTO_COMPARISON_FAILED ' . $e->getMessage());
            }
            $outcome = 'success'; $reason = null;
            // Une erreur APRÈS persistance (ex. réconciliation) ne doit pas marquer le job
            // KO dans la FIFO : l'expertise est persistée et exploitable, le rapprochement est
            // déjà chaîné. On journalise mais on rend SUCCESS quand même.
            $rc = $this->reconcileLocal($song, $run, $revision, $output);

            return $outcome === 'success' ? Command::SUCCESS : $rc;
        } catch (\Throwable $e) {
            // Fail-closed mais traçable : plus de subprocess_exit_1 aveugle.
            // Une exception APRÈS persistance (ex. réconciliation) ne doit pas
            // écraser le statut success : le résultat est persisté, donc exploitable.
            $code = 'worker_exception';
            if ($outcome !== 'success') $reason = $code;
            $stderr = get_class($e) . ': ' . $e->getMessage() . ($outcome === 'success' ? ' (après persistance)' : '');
            $output->writeln("EZS_PROFILE_DIAG job=$id song=$song run=$run revision=$revision stage=$stage code=$code");
            $output->writeln('QUEUE_ERROR ProfileExpertise: profile_' . $stage . '_' . $code . ' ' . $stderr);
            return Command::FAILURE;
        } finally {
            \Shared\Quota\AttemptLedger::finish($ctx, $outcome, $reason ?? 'worker_exception', $stderr);
        }
    }
}
