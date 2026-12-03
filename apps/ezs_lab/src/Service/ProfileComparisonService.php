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

    private function verdict(string $id, mixed $a, mixed $e, array $src): string
    {
        if ($e === null && $src === []) return 'non_documente';
        if ($a === null && ($e === null || $e === '' || $e === [])) return 'non_documente';
        if ($a === null) return 'non_documente';
        if ($this->equals($id, $a, $e)) return 'bon';
        return 'faux';
    }

    private function equals(string $id, mixed $a, mixed $e): bool
    {
        switch ($id) {
            case '2': // durée : comparer en secondes
                $as = $this->toSeconds($a); $es = $this->toSeconds($e);
                if ($as === null || $es === null) return $this->loose($a, $e);
                return abs($as - $es) <= (self::TOLERANCE['2'] ?? 2.0);
            case '4': // tempo : comparer en BPM
                $ab = $this->toBpm($a); $eb = $this->toBpm($e);
                if ($ab === null || $eb === null) return $this->loose($a, $e);
                return abs($ab - $eb) <= (self::TOLERANCE['4'] ?? 2.0);
            case '3': // mesure "4/4"
                $na = is_array($a) ? (($a['numerator'] ?? '?') . '/' . ($a['denominator'] ?? '?')) : $this->norm($a);
                return $this->norm($na) === $this->norm($e);
            case '5': // tonalité (équivalences FR/EN : Do majeur == C major)
                $na = is_array($a) ? trim(($a['tonic'] ?? '') . ' ' . ($a['mode'] ?? '')) : $this->norm($a);
                $ne = is_array($e) ? trim(($e['tonic'] ?? '') . ' ' . ($e['mode'] ?? '')) : $this->norm($e);
                return $this->normKey($na) === $this->normKey($ne);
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
        foreach ($sa as $x) { if ($x === '') continue; foreach ($se as $y) { if ($y !== '' && ($x === $y || str_contains($y, $x) || str_contains($x, $y))) return true; } }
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
