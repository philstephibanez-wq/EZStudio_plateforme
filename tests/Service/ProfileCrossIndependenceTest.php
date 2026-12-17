<?php

declare(strict_types=1);

namespace App\Tests\Service;

use EZSLab\Service\Database;
use EZSLab\Service\ProfileComparisonService;
use EZSLab\Service\ProfileExpertiseJob;
use PHPUnit\Framework\TestCase;

/**
 * Anti-régression : indépendance analyse × expertise × rapprochement.
 * - comparaison : équivalence d'octave (item 4), enharmoniques + modulation (item 5) ;
 * - computeAndPersistCross : rapprochement d'un run d'analyse avec l'expertise d'un AUTRE run ;
 * - lecture expertise sans lancement : latestValidResult (repli cross-run) et allValidResultsForSong.
 */
final class ProfileCrossIndependenceTest extends TestCase
{
    private function compare(array $labItems, array $expItems): array
    {
        $lines = [];
        foreach ($expItems as $id => $e) {
            $lines[] = json_encode(['item_id' => $id, 'valeur' => $e['valeur'] ?? null, 'sources' => $e['sources'] ?? ['https://x']], JSON_UNESCAPED_UNICODE);
        }
        $svc = new ProfileComparisonService();
        $out = [];
        foreach ($svc->compare($labItems, implode("\n", $lines)) as $id => $c) {
            $out[$id] = $c['verdict'];
        }
        return $out;
    }

    private function lab(array $values): array
    {
        $items = [];
        foreach ($values as $id => $v) {
            $items[$id] = ['state' => $v === null ? 'unknown' : 'known', 'value' => $v];
        }
        return $items;
    }

    public function testTempoOctaveEquivalenceIsBon(): void
    {
        // Tracker à 2× la pulsation perçue (152 vs 75 à la noire) : même tempo.
        $v = $this->compare(
            $this->lab(['4' => ['bpm' => 152.0, 'unit' => 'quarter', 'tracker_bpm' => 152.0]]),
            ['4' => ['valeur' => ['bpm' => 75, 'unit' => 'noire'], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['4']);
        // Subdivision pointée (x1.5) : 117 vs 176.
        $v = $this->compare(
            $this->lab(['4' => ['bpm' => 117.454, 'unit' => 'quarter', 'tracker_bpm' => 117.454]]),
            ['4' => ['valeur' => ['bpm' => 176, 'unit' => 'noire'], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['4']);
        // Écart réel hors octave : faux.
        $v = $this->compare(
            $this->lab(['4' => ['bpm' => 100.0, 'unit' => 'noire', 'tracker_bpm' => 100.0]]),
            ['4' => ['valeur' => ['bpm' => 130, 'unit' => 'noire'], 'sources' => ['https://x']]]
        );
        $this->assertSame('faux', $v['4']);
        // Tolérance d'octave à 5 % : 204 vs 133 (ratio 1.534) = bon.
        $v = $this->compare(
            $this->lab(['4' => ['bpm' => null, 'unit' => null, 'tracker_bpm' => 204.0]]),
            ['4' => ['valeur' => ['bpm' => 133, 'unit' => 'noire'], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['4']);
    }

    public function testKeyEnharmonicEquivalenceIsBon(): void
    {
        // D# minor == Mi bémol mineur (même classe de hauteur).
        $v = $this->compare(
            $this->lab(['5' => ['tonic' => 'D#', 'mode' => 'minor']]),
            ['5' => ['valeur' => ['tonic' => 'Mi bémol', 'mode' => 'mineur'], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['5']);
    }

    public function testKeyModulationFieldMatchesExpertise(): void
    {
        // L'analyse déclare la tonalité globale en majeur mais la modulation correspond à l'expertise.
        $v = $this->compare(
            $this->lab(['5' => ['tonic' => 'D#', 'mode' => 'major', 'modulation' => 'G# minor']]),
            ['5' => ['valeur' => ['tonic' => 'Sol dièse', 'mode' => 'mineur'], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['5']);
    }

    public function testKeyRelativeMajorMinorIsEqual(): void
    {
        // Si bémol majeur et Sol mineur sont RELATIVES (même armure) -> bon.
        $v = $this->compare(
            $this->lab(['5' => ['tonic' => 'A#', 'mode' => 'major']]),
            ['5' => ['valeur' => ['tonic' => 'Sol', 'mode' => 'mineur'], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['5']);
        // La majeur vs Mi mineur : 5 demi-tons, PAS relatives -> faux.
        $v = $this->compare(
            $this->lab(['5' => ['tonic' => 'La', 'mode' => 'majeur']]),
            ['5' => ['valeur' => ['tonic' => 'Mi', 'mode' => 'mineur'], 'sources' => ['https://x']]]
        );
        $this->assertSame('faux', $v['5']);
    }

    public function testCatalogueApplySortAndLetterFilter(): void
    {
        $songs = [
            ['id' => 1, 'title' => 'Breakfast In America', 'artist' => 'Supertramp'],
            ['id' => 2, 'title' => 'Aline', 'artist' => 'Christophe'],
            ['id' => 3, 'title' => 'Étoile', 'artist' => 'Zaz'],
        ];
        // Tri par défaut (titre), insensible à la casse.
        [$out, $sort, $letter] = \EZSLab\Controller\WorkbenchController::applySort($songs, 'pwned', '1');
        self::assertSame('titre', $sort);
        self::assertSame('', $letter);
        self::assertSame([2, 1, 3], array_column($out, 'id'));
        // Tri par interprète.
        [$out] = \EZSLab\Controller\WorkbenchController::applySort($songs, 'interprete', '');
        self::assertSame([2, 1, 3], array_column($out, 'id')); // Christophe, Supertramp, Zaz
        // Filtre lettre sur le titre (accent ramené : É -> E).
        [$out, , $letter] = \EZSLab\Controller\WorkbenchController::applySort($songs, 'titre', 'e');
        self::assertSame('E', $letter);
        self::assertSame([3], array_column($out, 'id'));
        // Filtre lettre sur l'interprète.
        [$out] = \EZSLab\Controller\WorkbenchController::applySort($songs, 'interprete', 'S');
        self::assertSame([1], array_column($out, 'id'));
    }

    /** BDD temporaire sous var/ (garde-fou de chemin du script Python). */
    private function tempDb(): string
    {
        $path = dirname(__DIR__, 2).'/var/tmp_cross_test_'.uniqid().'.sqlite';
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec('CREATE TABLE profile_expertise_prompt_revision(id INTEGER PRIMARY KEY, created_at TEXT)');
        $pdo->exec("CREATE TABLE profile_gemini_results(song_id INTEGER, source_run_id INTEGER, prompt_revision_id INTEGER, jsonl TEXT, model TEXT DEFAULT 'gemini')");
        $pdo->exec('CREATE TABLE profile_reconciliations_v4(song_id INTEGER, source_run_id INTEGER, prompt_revision_id INTEGER, reference_sha256 TEXT, qualification_revision TEXT, report_json TEXT, created_at TEXT)');
        $pdo->exec('CREATE TABLE profile_comparisons(song_id INTEGER, source_run_id INTEGER, model TEXT, verdicts_json TEXT, created_at TEXT, PRIMARY KEY(song_id, source_run_id))');
        return $path;
    }

    private function jobWithDb(string $path): ProfileExpertiseJob
    {
        $ref = new \ReflectionClass(ProfileExpertiseJob::class);
        $svc = $ref->newInstanceWithoutConstructor();
        $ref->getProperty('db')->setValue($svc, new Database($path));
        return $svc;
    }

    public function testLatestValidResultFallsBackAcrossRuns(): void
    {
        $path = $this->tempDb();
        try {
            $pdo = new \PDO('sqlite:'.$path);
            $pdo->exec("INSERT INTO profile_expertise_prompt_revision(id, created_at) VALUES (35, '2026-12-01T00:00:00+00:00')");
            // Expertise persistée sur l'ancien run 560 ; le run courant 606 n'en a pas.
            $jsonl = json_encode(['item_id' => '2', 'valeur' => 166, 'sources' => ['https://x']]);
            $pdo->exec("INSERT INTO profile_gemini_results(song_id, source_run_id, prompt_revision_id, jsonl) VALUES (10, 560, 35, ".$pdo->quote($jsonl).")");
            // Rapport de réconciliation v2 valide (attendu par acceptedReport).
            $qual = file_get_contents(dirname(__DIR__, 2).'/shared/config/profile/qualification.json');
            $qualRev = json_decode($qual, true)['revision'].'+'.hash('sha256', str_replace("\r\n", "\n", (string) $qual));
            $rows = [];
            foreach (['1a','1b','1c','2','3','4','5','6','7','8','9'] as $it) {
                $rows[] = ['item_id' => $it, 'state' => 'known', 'reference' => ['item_id' => $it, 'valeur' => null, 'sources' => ['https://x']]];
            }
            $report = json_encode(['schema' => 'ezstudio.profile.reconciliation.v2', 'errors' => [], 'rows' => $rows]);
            $pdo->exec("INSERT INTO profile_reconciliations_v4(song_id, source_run_id, prompt_revision_id, reference_sha256, qualification_revision, report_json, created_at) VALUES (10, 560, 35, '".hash('sha256', $jsonl)."', ".$pdo->quote($qualRev).", ".$pdo->quote($report).", '2026-12-01T00:00:00+00:00')");
            $svc = $this->jobWithDb($path);
            $report = $svc->latestValidResult(10, 606, 35);
            self::assertNotNull($report);
            self::assertSame(560, $report['run']);
            self::assertTrue($report['fallback'] ?? false);
            self::assertSame(560, $report['fallback_run'] ?? null);
            // Lecture seule : aucune ligne de job créée (pas de table de queue ici, et aucun appel réseau).
            $all = $svc->allValidResultsForSong(10);
            self::assertCount(1, $all);
            self::assertSame(560, $all[0]['run']);
        } finally {
            @unlink($path);
        }
    }

    public function testComputeAndPersistCrossUsesExpertiseOfOtherRun(): void
    {
        $python = getenv('EZSTUDIO_PROFILE_PYTHON') ?: 'H:/Python/pythoncore-3.14-64/python.exe';
        if (!is_file($python)) {
            self::markTestSkipped('python requis pour la projection canonique');
        }
        $src = dirname(__DIR__, 2).'/data/databases/EZS_Lab.sqlite';
        if (!is_file($src)) {
            self::markTestSkipped('BDD lab requise pour copier un run réel');
        }
        $path = $this->tempDb();
        try {
            $pdo = new \PDO('sqlite:'.$path);
            $pdo->exec('CREATE TABLE songs(id INTEGER PRIMARY KEY, title TEXT, artist TEXT, audio_sha256 TEXT, profile_documentary_json TEXT)');
            $pdo->exec('CREATE TABLE scientific_runs(id INTEGER PRIMARY KEY, song_id INTEGER, item TEXT, state TEXT, diagnostics_json TEXT)');
            // Copie d'un vrai run terminé (données réelles) + expertise sur un AUTRE run.
            $real = new \PDO('sqlite:'.$src);
            $row = $real->query("SELECT sr.id, sr.song_id, sr.item, sr.state, sr.diagnostics_json, s.title, s.artist, s.audio_sha256, s.profile_documentary_json FROM scientific_runs sr JOIN songs s ON s.id=sr.song_id WHERE sr.item='profile' AND sr.state='done' ORDER BY sr.id DESC LIMIT 1")->fetch(\PDO::FETCH_ASSOC);
            self::assertIsArray($row);
            $st = $pdo->prepare('INSERT INTO songs VALUES(?,?,?,?,?)');
            $st->execute([$row['song_id'], $row['title'], $row['artist'], $row['audio_sha256'], $row['profile_documentary_json']]);
            $st = $pdo->prepare('INSERT INTO scientific_runs VALUES(?,?,?,?,?)');
            $st->execute([$row['id'], $row['song_id'], 'profile', 'done', $row['diagnostics_json']]);
            $pdo->exec("INSERT INTO profile_expertise_prompt_revision(id, created_at) VALUES (35, '2026-12-01T00:00:00+00:00')");
            $jsonl = implode("\n", [
                json_encode(['item_id' => '2', 'valeur' => 166, 'sources' => ['https://x']]),
                json_encode(['item_id' => '3', 'valeur' => ['numerator' => 4, 'denominator' => 4], 'sources' => ['https://x']]),
            ]);
            $expRun = (int) $row['id'] + 1000; // run d'expertise DISTINCT du run d'analyse
            $pdo->exec("INSERT INTO profile_gemini_results(song_id, source_run_id, prompt_revision_id, jsonl) VALUES ({$row['song_id']}, $expRun, 35, ".$pdo->quote($jsonl).")");

            putenv('EZSTUDIO_PROFILE_PYTHON='.$python);
            $svc = new ProfileComparisonService();
            $db = new Database($path);
            $out = $svc->computeAndPersistCross($db, (int) $row['song_id'], (int) $row['id'], $expRun);
            self::assertArrayHasKey('2', $out);
            // Persisté pour le run d'ANALYSE (pas celui de l'expertise).
            $rowCmp = $pdo->query("SELECT verdicts_json FROM profile_comparisons WHERE song_id={$row['song_id']} AND source_run_id={$row['id']}")->fetchColumn();
            self::assertIsString($rowCmp);
            $decoded = json_decode((string) $rowCmp, true);
            self::assertSame($out['2']['verdict'], $decoded['2']['verdict']);
        } finally {
            putenv('EZSTUDIO_PROFILE_PYTHON');
            @unlink($path);
        }
    }
}
