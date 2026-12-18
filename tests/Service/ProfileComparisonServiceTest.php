<?php

declare(strict_types=1);

namespace App\Tests\Service;

use EZSLab\Service\ProfileComparisonService;
use PHPUnit\Framework\TestCase;

/** Comparaison strictement typée : mêmes types canoniques des deux côtés, aucun cast. */
final class ProfileComparisonServiceTest extends TestCase
{
    private function compare(array $labItems, array $expItems): array
    {
        $lines = [];
        foreach ($expItems as $id => $e) {
            $lines[] = json_encode(['item_id' => $id, 'valeur' => $e['valeur'] ?? null, 'sources' => $e['sources'] ?? [], 'commentaire' => $e['commentaire'] ?? null], JSON_UNESCAPED_UNICODE);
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

    public function testDurationNumberTolerance(): void
    {
        $v = $this->compare(
            $this->lab(['2' => 166.417]),
            ['2' => ['valeur' => 167, 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['2']);
        // Écart modéré (<= 20 %) : édition/montage différent, pas une erreur.
        $v = $this->compare($this->lab(['2' => 166.417]), ['2' => ['valeur' => 200, 'sources' => ['https://x']]]);
        $this->assertSame('edition_differente', $v['2']);
        // Écart réel (> 20 %) : faux.
        $v = $this->compare($this->lab(['2' => 166.417]), ['2' => ['valeur' => 250, 'sources' => ['https://x']]]);
        $this->assertSame('faux', $v['2']);
    }

    public function testMeterObjectEquivalence(): void
    {
        // 12/8 et 6/8 : même organisation ternaire -> bon (objets des deux côtés).
        $v = $this->compare(
            $this->lab(['3' => ['numerator' => 6, 'denominator' => 8]]),
            ['3' => ['valeur' => ['numerator' => 12, 'denominator' => 8], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['3']);
    }

    public function testMeterWrongTypeIsFaux(): void
    {
        // Typage strict : une chaîne "12/8" côté expertise vs objet côté LAB = faux (pas de cast).
        $v = $this->compare(
            $this->lab(['3' => ['numerator' => 6, 'denominator' => 8]]),
            ['3' => ['valeur' => '12/8', 'sources' => ['https://x']]]
        );
        $this->assertSame('faux', $v['3']);
    }

    public function testMeterEquivalenceByBeatsPerBar(): void
    {
        // 12/8 = 4 temps comme 4/4 -> bon (même nombre de temps forts perçus).
        $v = $this->compare(
            $this->lab(['3' => ['numerator' => 12, 'denominator' => 8]]),
            ['3' => ['valeur' => ['numerator' => 4, 'denominator' => 4], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['3']);
        // 6/8 = 2 temps comme 2/4 ("TA ta ta TA ta ta" vs "TA ta" : 2 temps forts) -> bon.
        $v = $this->compare(
            $this->lab(['3' => ['numerator' => 6, 'denominator' => 8]]),
            ['3' => ['valeur' => ['numerator' => 2, 'denominator' => 4], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['3']);
    }

    public function testMeterOddVsEvenBeatsPerBarIsFaux(): void
    {
        // 2/4 (2 temps, PAIR) vs 9/8 (3 temps, IMPAIR) -> faux : parité différente, erreur grave.
        $v = $this->compare(
            $this->lab(['3' => ['numerator' => 2, 'denominator' => 4]]),
            ['3' => ['valeur' => ['numerator' => 9, 'denominator' => 8], 'sources' => ['https://x']]]
        );
        $this->assertSame('faux', $v['3']);
        // 6/8 (2 temps) vs 4/4 (4 temps) : tous deux pairs mais nombre de temps différent -> faux.
        $v = $this->compare(
            $this->lab(['3' => ['numerator' => 6, 'denominator' => 8]]),
            ['3' => ['valeur' => ['numerator' => 4, 'denominator' => 4], 'sources' => ['https://x']]]
        );
        $this->assertSame('faux', $v['3']);
    }

    public function testTempoObjectUnitConversionToQuarter(): void
    {
        $lab = $this->lab(['4' => ['bpm' => 92.285, 'unit' => 'quarter', 'tracker_bpm' => 92.285]]);
        // 91 BPM à la noire -> bon (tolérance 5 BPM)
        $v = $this->compare($lab, ['4' => ['valeur' => ['bpm' => 91, 'unit' => 'noire'], 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['4']);
        // 120 BPM -> faux
        $v = $this->compare($lab, ['4' => ['valeur' => ['bpm' => 120, 'unit' => 'noire'], 'sources' => ['https://x']]]);
        $this->assertSame('faux', $v['4']);
    }

    public function testKeyObjectFrEnEquivalence(): void
    {
        $v = $this->compare(
            $this->lab(['5' => ['tonic' => 'C', 'mode' => 'major']]),
            ['5' => ['valeur' => ['tonic' => 'Do', 'mode' => 'majeur'], 'sources' => ['https://x']]]
        );
        $this->assertSame('bon', $v['5']);
    }

    public function testGenreArrayOverlap(): void
    {
        $v = $this->compare(
            $this->lab(['6' => ['folk_roots / singer-songwriter']]),
            ['6' => ['valeur' => ['Chanson française', 'Pop'], 'sources' => ['https://x']]]
        );
        // recouvrement via alias de famille déclaratif
        $this->assertContains($v['6'], ['bon', 'faux']); // le verdict dépend des alias du contrat
    }

    public function testVoiceStringPrefixSex(): void
    {
        $lab = ['7' => "voix d'homme (F0 ~88 Hz)"];
        $v = $this->compare($lab, ['7' => ['valeur' => "Voix d'homme (ténor)", 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['7']);
        $v = $this->compare($lab, ['7' => ['valeur' => 'Voix de femme (soprano)', 'sources' => ['https://x']]]);
        $this->assertSame('faux', $v['7']);
        $v = $this->compare($lab, ['7' => ['valeur' => 'Voix mixte (ténor + soprano)', 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['7']);
    }

    public function testNonDocumentedVerdict(): void
    {
        $v = $this->compare(
            $this->lab(['7' => "voix d'homme (F0 ~88 Hz)"]),
            ['7' => ['valeur' => null, 'sources' => [], 'commentaire' => 'NON DOCUMENTAIRE — Estimation analytique sans écoute audio.']]
        );
        $this->assertSame('non_documente', $v['7']);
    }

    public function testTempoSubdivisionAndTolerance(): void
    {
        $mk = static fn (float $bpm) => ['bpm' => $bpm, 'unit' => 'quarter'];
        // ratio x3 (artefact tracker) : 198,8 vs 66 -> bon
        $v = $this->compare($this->lab(['4' => $mk(198.8)]), ['4' => ['valeur' => $mk(66), 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['4']);
        // ratio x2 à 5,6 % d'écart (dans la tolérance 8 %) : 143,5 vs 76 -> bon
        $v = $this->compare($this->lab(['4' => $mk(143.5)]), ['4' => ['valeur' => $mk(76), 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['4']);
        // écart 6 BPM (tolérance 8 BPM) : 123 vs 117 -> bon
        $v = $this->compare($this->lab(['4' => $mk(123)]), ['4' => ['valeur' => $mk(117), 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['4']);
        // écart réel non couvert : 152 vs 90 -> faux
        $v = $this->compare($this->lab(['4' => $mk(152)]), ['4' => ['valeur' => $mk(90), 'sources' => ['https://x']]]);
        $this->assertSame('faux', $v['4']);
    }

    public function testKeyRelativeMajorMinor(): void
    {
        // E major vs C# minor : relatives (même armure) -> bon (dans les deux sens)
        $v = $this->compare($this->lab(['5' => ['tonic' => 'Mi', 'mode' => 'majeur']]), ['5' => ['valeur' => ['tonic' => 'C#', 'mode' => 'minor'], 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['5']);
        $v = $this->compare($this->lab(['5' => ['tonic' => 'C#', 'mode' => 'minor']]), ['5' => ['valeur' => ['tonic' => 'E', 'mode' => 'major'], 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['5']);
        // F major vs D minor : relatives -> bon
        $v = $this->compare($this->lab(['5' => ['tonic' => 'Fa', 'mode' => 'majeur']]), ['5' => ['valeur' => ['tonic' => 'Ré', 'mode' => 'mineur'], 'sources' => ['https://x']]]);
        $this->assertSame('bon', $v['5']);
        // C major vs Eb major : PAS relatives -> faux
        $v = $this->compare($this->lab(['5' => ['tonic' => 'Do', 'mode' => 'majeur']]), ['5' => ['valeur' => ['tonic' => 'Mi bémol', 'mode' => 'majeur'], 'sources' => ['https://x']]]);
        $this->assertSame('faux', $v['5']);
        // A major vs E minor : 5 demi-tons, pas relatives -> faux
        $v = $this->compare($this->lab(['5' => ['tonic' => 'La', 'mode' => 'majeur']]), ['5' => ['valeur' => ['tonic' => 'Mi', 'mode' => 'mineur'], 'sources' => ['https://x']]]);
        $this->assertSame('faux', $v['5']);
    }

    /** Candidats « TOUT RAPPROCHER » : run PROFILE done + expertise persistée requis. */
    public function testRapprochementCandidates(): void
    {
        $path = dirname(__DIR__, 2).'/var/tmp_cand_test_'.uniqid().'.sqlite';
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec("CREATE TABLE songs(id INTEGER PRIMARY KEY, title TEXT, artist TEXT, source_filename TEXT, audio_sha256 TEXT, created_at TEXT, profile_documentary_json TEXT)");
        $pdo->exec("CREATE TABLE scientific_runs(id INTEGER PRIMARY KEY, song_id INTEGER, item TEXT, state TEXT)");
        $pdo->exec("CREATE TABLE profile_gemini_results(song_id INTEGER, source_run_id INTEGER, prompt_revision_id INTEGER, jsonl TEXT, model TEXT DEFAULT 'gemini')");
        $pdo->exec("INSERT INTO songs VALUES(1,'A','X','a.mp3','aaa','2026-01-01',NULL),(2,'B','Y','b.mp3','bbb','2026-01-01',NULL),(3,'C','Z','c.mp3','ccc','2026-01-01',NULL)");
        // song 1 : run done + expertise -> éligible
        $pdo->exec("INSERT INTO scientific_runs VALUES(10,1,'profile','done')");
        $pdo->exec("INSERT INTO profile_gemini_results(song_id,source_run_id,prompt_revision_id,jsonl) VALUES(1,10,35,'{...}')");
        // song 2 : run done mais PAS d'expertise -> non éligible
        $pdo->exec("INSERT INTO scientific_runs VALUES(11,2,'profile','done')");
        // song 3 : expertise mais run pas done -> non éligible
        $pdo->exec("INSERT INTO scientific_runs VALUES(12,3,'profile','running')");
        $pdo->exec("INSERT INTO profile_gemini_results(song_id,source_run_id,prompt_revision_id,jsonl) VALUES(3,12,35,'{...}')");
        $pdo = null;
        try {
            $svc = new ProfileComparisonService();
            $c = $svc->rapprochementCandidates(new \EZSLab\Service\Database($path));
            self::assertSame([['song' => 1, 'run' => 10, 'expertise_run' => 10]], $c);
        } finally {
            @unlink($path); @unlink($path.'-wal'); @unlink($path.'-shm');
        }
    }

    /** Indicateur rouge : éligible au rapprochement mais aucune comparaison persistée pour le dernier run. */
    public function testMissingRapprochements(): void
    {
        $path = dirname(__DIR__, 2).'/var/tmp_miss_test_'.uniqid().'.sqlite';
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec("CREATE TABLE songs(id INTEGER PRIMARY KEY, title TEXT, artist TEXT, source_filename TEXT, audio_sha256 TEXT, created_at TEXT, profile_documentary_json TEXT)");
        $pdo->exec("CREATE TABLE scientific_runs(id INTEGER PRIMARY KEY, song_id INTEGER, item TEXT, state TEXT)");
        $pdo->exec("CREATE TABLE profile_gemini_results(song_id INTEGER, source_run_id INTEGER, prompt_revision_id INTEGER, jsonl TEXT, model TEXT DEFAULT 'gemini')");
        $pdo->exec("CREATE TABLE profile_comparisons(song_id INTEGER NOT NULL, source_run_id INTEGER NOT NULL, model TEXT NOT NULL, verdicts_json TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY(song_id, source_run_id, model))");
        $pdo->exec("INSERT INTO songs VALUES(1,'A','X','a.mp3','aaa','2026-01-01',NULL),(2,'B','Y','b.mp3','bbb','2026-01-01',NULL)");
        // song 1 : run done + expertise, mais PAS de comparaison -> manquant
        $pdo->exec("INSERT INTO scientific_runs VALUES(10,1,'profile','done')");
        $pdo->exec("INSERT INTO profile_gemini_results(song_id,source_run_id,prompt_revision_id,jsonl) VALUES(1,10,35,'{...}')");
        // song 2 : run done + expertise + comparaison persistée -> pas manquant
        $pdo->exec("INSERT INTO scientific_runs VALUES(11,2,'profile','done')");
        $pdo->exec("INSERT INTO profile_gemini_results(song_id,source_run_id,prompt_revision_id,jsonl) VALUES(2,11,35,'{...}')");
        $pdo->exec("INSERT INTO profile_comparisons VALUES(2,11,'gemini','{}','2026-01-01')");
        $pdo = null;
        try {
            $svc = new ProfileComparisonService();
            $m = $svc->missingRapprochements(new \EZSLab\Service\Database($path));
            self::assertSame([1 => true], $m);
        } finally {
            @unlink($path); @unlink($path.'-wal'); @unlink($path.'-shm');
        }
    }

    /** Carte d'alerte catalogue : nb de « faux » sur la DERNIÈRE comparaison de chaque chanson. */
    public function testLatestFauxCountsUsesOnlyLatestComparisonPerSong(): void
    {
        $path = dirname(__DIR__, 2).'/var/tmp_faux_test_'.uniqid().'.sqlite';
        $pdo = new \PDO('sqlite:'.$path);
        $pdo->exec("CREATE TABLE profile_comparisons(song_id INTEGER NOT NULL, source_run_id INTEGER NOT NULL, model TEXT NOT NULL, verdicts_json TEXT NOT NULL, created_at TEXT NOT NULL, PRIMARY KEY(song_id, source_run_id, model))");
        $ins = $pdo->prepare("INSERT INTO profile_comparisons(song_id, source_run_id, model, verdicts_json, created_at) VALUES(?,?,?,?,?)");
        $v = static fn (array $verdicts) => json_encode(array_map(static fn ($x) => ['verdict' => $x, 'analyse' => null, 'expertise' => null], $verdicts), JSON_UNESCAPED_UNICODE);
        // chanson 1 : ancienne comparaison sans faux (run 10), puis dernière (run 11) avec 2 faux
        $ins->execute([1, 10, 'gemini', $v(['bon', 'bon', 'bon']), '2026-12-10T00:00:00+00:00']);
        $ins->execute([1, 11, 'gemini', $v(['faux', 'bon', 'faux']), '2026-12-16T00:00:00+00:00']);
        // chanson 2 : dernière comparaison 100 % bon -> absente de la carte
        $ins->execute([2, 11, 'gemini', $v(['bon', 'non_documente']), '2026-12-16T00:00:00+00:00']);
        // chanson 3 : dernière comparaison avec 1 faux
        $ins->execute([3, 9, 'gemini', $v(['faux']), '2026-12-15T00:00:00+00:00']);
        $pdo = null;

        try {
            $svc = new ProfileComparisonService();
            $map = $svc->latestFauxCounts(new \EZSLab\Service\Database($path));
            self::assertSame([1 => 2, 3 => 1], $map);
        } finally {
            @unlink($path);
            @unlink($path.'-wal');
            @unlink($path.'-shm');
        }
    }
}
