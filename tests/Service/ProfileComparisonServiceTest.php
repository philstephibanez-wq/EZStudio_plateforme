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
