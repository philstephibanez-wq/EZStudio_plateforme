<?php
declare(strict_types=1);
// R12: consultation (monitor/read) must be independent of title/artist metadata,
// while admission keeps every existing requirement. Exercises the real controller,
// real ProfileExpertiseJob SQL and real OrchestratorQueueClient protocol on an
// in-memory LAB database (SqlitePathGuard accepts ':memory:').
namespace EZS_Tests_R12;

use App\Service\OrchestratorQueueClient;
use EZSLab\Controller\ProfileChatGptController;
use EZSLab\Service\Database;
use EZSLab\Service\ProfileExpertiseJob;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;

require dirname(__DIR__, 2).'/vendor/autoload.php';

/** @var list<string> $requests Recorded Orchestrator HTTP calls. */
$requests = [];
$client = new MockHttpClient(function (string $method, string $url) use (&$requests): MockResponse {
    $requests[] = $method.' '.$url;
    if (str_contains($url, 'profile-expertise-state')) {
        return new MockResponse(json_encode(['ok' => true, 'state' => [
            'queue_id' => 659, 'status' => 'waiting', 'progress' => 0,
            'has_error' => false, 'attempts' => 1, 'prompt_revision_id' => 9,
        ]]), ['http_code' => 200]);
    }
    if (str_contains($url, '/api/queue/dispatch')) {
        return new MockResponse(json_encode(['ok' => true, 'queue_id' => 700, 'source' => 'lab',
            'status' => 'waiting', 'progress' => 0, 'created_at' => '2026-12-01T00:00:00Z']), ['http_code' => 200]);
    }
    return new MockResponse(json_encode(['error' => 'unexpected']), ['http_code' => 503]);
});

$db = new Database(':memory:');
$pdo = $db->pdo();
$pdo->exec("CREATE TABLE scientific_runs (id INTEGER PRIMARY KEY AUTOINCREMENT, song_id INTEGER NOT NULL, item TEXT NOT NULL, state TEXT NOT NULL)");
$pdo->exec("CREATE TABLE profile_expertise_prompt_active (id INTEGER PRIMARY KEY, revision_id INTEGER NOT NULL)");
// Song #58 regression case: completed PROFILE run, interpreter left empty.
$pdo->exec("INSERT INTO songs (id, title, artist, source_filename, audio_sha256, created_at) VALUES
    (58, 'Blue Rondo à la Turk', '', 'blue-rondo.flac', 'sha58', '2026-12-01T00:00:00Z'),
    (21, 'Take Five', 'Dave Brubeck', 'take-five.flac', 'sha21', '2026-12-01T00:00:00Z')");
$pdo->exec("INSERT INTO scientific_runs (id, song_id, item, state) VALUES
    (350, 58, 'profile', 'done'), (355, 21, 'profile', 'done'), (999, 21, 'profile', 'running')");
$pdo->exec("INSERT INTO profile_expertise_prompt_active (id, revision_id) VALUES (1, 9)");

$jobs = new ProfileExpertiseJob($db, new OrchestratorQueueClient($client, 'http://orchestrator.test'));
$controller = new ProfileChatGptController();

function call(ProfileChatGptController $controller, ProfileExpertiseJob $jobs, array $fields): JsonResponse
{
    $request = Request::create('http://127.0.0.1/workbench/profile/expertise-chatgpt', 'POST', $fields, [], [],
        ['REMOTE_ADDR' => '127.0.0.1', 'HTTP_ORIGIN' => 'http://127.0.0.1', 'HTTP_X_EZS_EXPERTISE' => 'chatgpt']);
    return $controller($request, $jobs);
}

function check(bool $value, string $label): void
{
    if (!$value) {
        throw new \RuntimeException('FAIL '.$label);
    }
    echo 'PASS '.$label.PHP_EOL;
}

// 1. Service level: consultation query ignores metadata, admission query keeps it.
check($jobs->candidates(58, 350) === [], 'admission query still refuses empty interpreter');
$consult = $jobs->candidates(58, 350, false);
check(count($consult) === 1 && (int) $consult[0]['revision'] === 9 && (int) $consult[0]['run'] === 350, 'consultation query accepts empty interpreter');
check(count($jobs->candidates(21, 355)) === 1, 'admission query keeps full metadata song');
check($jobs->candidates(21, 999, false) === [], 'consultation still requires a done PROFILE run');

// 2. Consultation without interpreter: FIFO state and reports readable, no dispatch.
$requests = [];
$response = call($controller, $jobs, ['song' => '58', 'run' => '350', 'monitor' => '1']);
$body = json_decode($response->getContent(), true);
check($response->getStatusCode() === 200, 'monitor without interpreter returns HTTP 200');
check(($body['queue_available'] ?? null) === true && ($body['queue_state']['status'] ?? null) === 'waiting', 'monitor without interpreter exposes canonical FIFO state');
check(!array_filter($requests, fn (string $r): bool => str_contains($r, '/api/queue/dispatch')), 'monitor never dispatches');
check($body['report'] === null, 'no historical report is invented');

$requests = [];
$response = call($controller, $jobs, ['song' => '58', 'run' => '350', 'read' => '1']);
check($response->getStatusCode() === 200 && json_decode($response->getContent(), true) === [], 'read without interpreter returns HTTP 200 without dispatch');
check(!array_filter($requests, fn (string $r): bool => str_contains($r, '/api/queue/dispatch')), 'read never dispatches');

// 3. Admission keeps every requirement.
$response = call($controller, $jobs, ['song' => '58', 'run' => '350']);
$body = json_decode($response->getContent(), true);
check($response->getStatusCode() === 422 && str_contains((string) ($body['error'] ?? ''), 'interprète'), 'admission refused without interpreter');
$response = call($controller, $jobs, ['song' => '21', 'run' => '999', 'monitor' => '1']);
$body = json_decode($response->getContent(), true);
check($response->getStatusCode() === 422 && str_contains((string) ($body['error'] ?? ''), 'Consultation indisponible'), 'consultation of a running analysis refused with explicit message');
$requests = [];
$response = call($controller, $jobs, ['song' => '21', 'run' => '355']);
$body = json_decode($response->getContent(), true);
check($response->getStatusCode() === 200 && ($body['queue_id'] ?? null) === 700 && (int) $body['revision'] === 9, 'admission with full metadata still dispatches');

// 4. Genuine FIFO outage keeps the report readable and is flagged queue_available=false (not an HTTP 422).
$closed = new MockHttpClient(fn (): MockResponse => new MockResponse('{"error":"down"}', ['http_code' => 503]));
$outageJobs = new ProfileExpertiseJob($db, new OrchestratorQueueClient($closed, 'http://orchestrator.test'));
$response = call($controller, $outageJobs, ['song' => '21', 'run' => '355', 'monitor' => '1']);
$body = json_decode($response->getContent(), true);
check($response->getStatusCode() === 200 && ($body['queue_available'] ?? true) === false && $body['queue_state'] === null, 'real FIFO outage flags queue_available=false, not missing metadata');

// 5. Historical reports: stored JSONL of the active revision stays readable for a metadata-less song.
$pdo->exec("INSERT INTO profile_chatgpt_results (song_id, source_run_id, prompt_revision_id, jsonl)
    VALUES (58, 350, 9, '{\"item_id\":\"2\",\"valeur\":280,\"sources\":[]}')");
$response = call($controller, $jobs, ['song' => '58', 'run' => '350', 'read' => '1']);
$body = json_decode($response->getContent(), true);
check($response->getStatusCode() === 200 && ($body['prompt_revision'] ?? null) === 9
    && str_contains((string) ($body['jsonl'] ?? ''), 'item_id'), 'stored report for song #350 remains accessible without interpreter');
$response = call($controller, $jobs, ['song' => '58', 'run' => '350', 'monitor' => '1']);
$body = json_decode($response->getContent(), true);
check(($body['report']['prompt_revision'] ?? null) === 9, 'monitor exposes the stored report without interpreter');

echo "R12_CONSULTATION_TESTS_OK=16\n";
