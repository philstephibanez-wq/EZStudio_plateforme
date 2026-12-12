<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Rapprochement analyse (mesures/canonique) vs expertise (documentaire).
 * Verdict par item : bon (vert) | faux (rouge) | non_documente (orange) | non_fourni (gris).
 */
final class ProfileComparisonService
{
    private const TOLERANCE = ['2' => 2.0, '4' => 2.0]; // durée (s), tempo (BPM)

    /**
     * @param array $analyseItems items canoniques (id => ['state'=>, 'value'=>]) ou rows ProfileItemsView
     * @param string $jsonl expertise JSONL (11 lignes)
     * @return array<string, array{verdict: string, analyse: mixed, expertise: mixed}>
     */
    public function compare(array $analyseItems, string $jsonl): array
    {
        $exp = [];
        foreach (preg_split('/\r?\n/', trim($jsonl)) as $line) {
            $line = trim($line);
            if (!str_starts_with($line, '{')) continue;
            $o = json_decode($line, true);
            if (is_array($o) && isset($o['item_id'])) $exp[(string) $o['item_id']] = $o;
        }
        $out = [];
        foreach (['1', '1a', '1b', '1c', '2', '3', '4', '5', '6', '7', '8', '9'] as $id) {
            $a = $analyseItems[$id] ?? null;
            if (!array_key_exists($id, $exp)) { $out[$id] = ['verdict' => 'non_fourni', 'analyse' => is_array($a) ? ($a['value'] ?? null) : $a, 'expertise' => null]; continue; }
            $e = $exp[$id];
            $aVal = is_array($a) ? ($a['value'] ?? null) : $a;
            $eVal = is_array($e) ? ($e['valeur'] ?? null) : null;
            $eSrc = is_array($e) ? ($e['sources'] ?? []) : [];
            $verdict = $this->verdict($id, $aVal, $eVal, $eSrc);
            $out[$id] = ['verdict' => $verdict, 'analyse' => $aVal, 'expertise' => $eVal];
        }
        return $out;
    }

    /** Items mesurés : seuls eux peuvent être « faux ». Les items documentaires sont bon / documente / non_documente. */
    private const MEASURED = ['2', '3', '4', '5'];

    private function verdict(string $id, mixed $a, mixed $e, array $src): string
    {
        if ($e === null && $src === []) return 'non_documente';
        if ($a === null && ($e === null || $e === '' || $e === [])) return 'non_documente';
        if ($a === null) return 'non_documente';
        // Items documentaires : jamais bon/faux — la valeur LAB est elle-même la dernière
        // expertise persistée ; une nouvelle expertise l'écrase. Verdict : documente.
        if (!in_array($id, self::MEASURED, true)) return 'documente';
        if ($this->equals($id, $a, $e)) return 'bon';
        return 'faux';
    }

    private function equals(string $id, mixed $a, mixed $e): bool
    {
        switch ($id) {
            case '2': // durée : comparer en secondes, tolérance relative (un écart de qq secondes n'est pas faux)
                $as = $this->toSeconds($a); $es = $this->toSeconds($e);
                if ($as === null || $es === null) return $this->loose($a, $e);
                return abs($as - $es) <= max(self::TOLERANCE['2'] ?? 2.0, 0.05 * $as);
            case '4': // tempo : comparer en BPM ramené à la noire (unité standard commune aux deux côtés)
                // Côté LAB, le facteur d unité (beat_unit) s applique au primary_bpm, pas au tracker_bpm.
                $ab = (is_array($a) && isset($a['primary_bpm']) && is_numeric($a['primary_bpm'])) ? (float) $a['primary_bpm'] : $this->toBpm($a);
                $eb = $this->toBpm($e);
                if ($ab === null || $eb === null) return $this->loose($a, $e);
                $ab *= $this->beatFactor(is_array($a) ? ($a['beat_unit'] ?? '') : '');
                $eb *= $this->beatFactor(is_array($e) ? ($e['unite'] ?? '') : '');
                return abs($ab - $eb) <= (self::TOLERANCE['4'] ?? 2.0);
            case '3': // mesure "4/4" — équivalences de notation : 12/8 == 6/8 (même organisation ternaire), fractions réduites
                $na = is_array($a) ? (($a['numerator'] ?? '?') . '/' . ($a['denominator'] ?? '?')) : $this->norm($a);
                return $this->meterKey($na) === $this->meterKey($e);
            case '5': // tonalité : équivalences FR/EN (Do majeur == C major == C)
                $na = is_array($a) ? trim(($a['tonic'] ?? '') . ' ' . ($a['mode'] ?? '')) : $this->norm($a);
                $ne = is_array($e) ? trim(($e['tonic'] ?? '') . ' ' . ($e['mode'] ?? '')) : $this->norm($e);
                $ka = $this->normKey($na);
                $ke = $this->normKey($ne);
                if ($ka === $ke) return true;
                // Mode absent d'un côté : comparer la tonique seule (C == Do majeur)
                $pa = preg_split('/\s+/', $ka) ?: [];
                $pe = preg_split('/\s+/', $ke) ?: [];
                return ($pa[0] ?? '') !== '' && ($pa[0] ?? '') === ($pe[0] ?? '');
            default: // documentaires : comparaison souple insensible casse/accents
                return $this->loose($a, $e);
        }
    }

    private function toSeconds(mixed $v): ?float
    {
        if (is_numeric($v)) return (float) $v;
        if (is_string($v) && preg_match('/(\d+):(\d{2})/', $v, $m)) return (float) $m[1] * 60 + (float) $m[2];
        return null;
    }

    private function toBpm(mixed $v): ?float
    {
        if (is_numeric($v)) return (float) $v;
        if (is_array($v)) { foreach (['bpm','tracker_bpm'] as $k) { if (isset($v[$k]) && is_numeric($v[$k])) return (float) $v[$k]; } }
        if (is_string($v) && preg_match('/(\d+(?:[.,]\d+)?)\s*BPM/i', $v, $m)) return (float) str_replace(',', '.', $m[1]);
        return null;
    }

    /** Facteur de conversion d'une unité de pulsation vers la noire (1 noire = 1). */
    private function beatFactor(string $unit): float
    {
        $u = mb_strtolower(trim($unit));
        return match (true) {
            str_contains($u, 'croche') => 0.5,
            str_contains($u, 'blanche') => 2.0,
            str_contains($u, 'pointée') || str_contains($u, 'dotted') => 1.5,
            default => 1.0, // noire et assimilés
        };
    }

    /** Clé d équivalence métrique : fraction réduite + 12/8 ramené à 6/8 (même nombre de temps ternaires). */
    private function meterKey(mixed $v): string
    {
        $v = $this->norm($v);
        if (preg_match('/^(\d+)\s*\/\s*(\d+)$/', $v, $m) === 1) {
            $n = (int) $m[1]; $d = (int) $m[2];
            if ($d === 8 && $n === 12) $n = 6; // 12/8 et 6/8 décrivent la même battue ternaire
            $g = 1;
            if ($n > 0 && $d > 0) { $x = $n; $y = $d; while ($y !== 0) { $t = $y; $y = $x % $y; $x = $t; } $g = $x; }
            if ($g > 1) { $n /= $g; $d /= $g; }
            return $n . '/' . $d;
        }
        return $v;
    }

        private function norm(mixed $v): string
    {
        return mb_strtolower(trim((string) (is_array($v) ? json_encode($v, JSON_UNESCAPED_UNICODE) : $v)));
    }

    /** Normalisation tonalité : traduit les notations FR/EN (do/ré/mi… ↔ C/D/E…, majeur/majeur ↔ major, mineur ↔ minor). */
    private function normKey(string $v): string
    {
        $v = $this->norm($v);
        $notes = ['do' => 'c', 'ré' => 'd', 're' => 'd', 'mi' => 'e', 'fa' => 'f', 'sol' => 'g', 'la' => 'a', 'si' => 'b'];
        foreach ($notes as $fr => $en) {
            $v = preg_replace('/\b' . preg_quote($fr, '/') . '\b/u', $en, $v);
        }
        $v = str_replace(['majeur', 'major'], 'major', $v);
        $v = str_replace(['mineur', 'minor'], 'minor', $v);
        return preg_replace('/\s+/', ' ', $v);
    }

    private function loose(mixed $a, mixed $e): bool
    {
        $aa = is_array($a) ? $a : [$a]; $ee = is_array($e) ? $e : [$e];
        // Aplatit les objets du LAB (ex. {"genre":"Pop"}) en leurs valeurs.
        $flat = function (mixed $x) use (&$flat): array {
            if (!is_array($x)) return [$x];
            $out = [];
            foreach ($x as $v) { foreach ($flat($v) as $s) { if (is_scalar($s)) $out[] = $s; } }
            return $out;
        };
        $sa = []; foreach ($aa as $x) { foreach ($flat($x) as $s) { $sa[] = $this->norm($s); } }
        $se = []; foreach ($ee as $y) { foreach ($flat($y) as $s) { $se[] = $this->norm($s); } }
        // Égalité exacte, ou inclusion de tokens (un seul côté) : « Christophe » matche
        // « Daniel Bevilacqua (Christophe) », mais « Christophe Maé » ne matche PAS (homonyme).
        $tokOf = function (string $x): array {
            $t = [];
            foreach (preg_split('/[^\p{L}\p{N}]+/u', $x) ?: [] as $w) { if (mb_strlen($w) >= 3) $t[$w] = true; }
            return $t;
        };
        foreach ($sa as $x) {
            if ($x === '') continue;
            foreach ($se as $y) {
                if ($y === '') continue;
                if ($x === $y) return true;
                $tx = $tokOf($x); $ty = $tokOf($y);
                if ($tx && $ty && (array_diff_key($ty, $tx) === [] || array_diff_key($tx, $ty) === [])) return true;
            }
        }
        // Correspondance par tokens (avec tolérance fuzzy 1 caractère sur les tokens longs).
        $tok = function (array $s): array {
            $t = [];
            foreach ($s as $x) { foreach (preg_split('/[^\p{L}\p{N}]+/u', $x) ?: [] as $w) { if (mb_strlen($w) >= 3) $t[$w] = true; } }
            return $t;
        };
        $ta = $tok($sa); $te = $tok($se);
        if ($ta && $te) {
            $inter = 0;
            foreach ($ta as $w => $_) {
                if (isset($te[$w])) { $inter++; continue; }
                foreach ($te as $v => $_) { if (mb_strlen($w) >= 5 && levenshtein($w, $v) <= 1) { $inter++; continue 2; } }
            }
            $union = count($ta + $te);
            if ($union > 0 && $inter / $union >= 0.6) return true;
        }
        return false;
    }
}
