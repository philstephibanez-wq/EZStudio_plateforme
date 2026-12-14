<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Rapprochement analyse (mesures/canonique) vs expertise (documentaire).
 * Verdict par item : bon (vert) | faux (rouge) | non_documente (orange) | non_fourni (gris).
 */
final class ProfileComparisonService
{
    private const TOLERANCE = ['2' => 2.0, '4' => 5.0]; // durée (s), tempo (BPM) — tolérance tempo à l'oreille humaine (~5 BPM)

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
            $eCom = is_array($e) ? ($e['commentaire'] ?? null) : null;
            $eSrc = is_array($e) ? ($e['sources'] ?? []) : [];
            // Aucun fallback : la comparaison porte UNIQUEMENT sur la valeur stockée en BDD.
            // Valeur absente -> verdict non_documente (jamais une valeur reconstituée).
            $nonDoc = is_string($eCom) && str_starts_with(mb_strtoupper(trim($eCom)), 'NON DOCUMENTAIRE');
            $verdict = $nonDoc ? 'non_documente' : $this->verdict($id, $aVal, $eVal, $eSrc);
            $out[$id] = ['verdict' => $verdict, 'analyse' => $aVal, 'expertise' => $eVal];
        }
        return $out;
    }

    /** Items mesurés : seuls eux peuvent être « faux ». Les items documentaires sont bon / documente / non_documente. */
    private const MEASURED = ['2', '3', '4', '5', '6', '7'];

    /** Registres de voix et sexe associé (comparaison générique item 7). */
    private const MALE_REGISTERS = ['ténor', 'tenor', 'baryton', 'baritone', 'basse', 'bass', 'voix d\'homme', 'male', 'masculin'];
    private const FEMALE_REGISTERS = ['soprano', 'mezzo', 'alto', 'contralto', 'voix de femme', 'female', 'féminin', 'féminine'];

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
                // Côté LAB : si tracker_bpm et primary_bpm sont à des niveaux différents
                // (écart ~x2, erreur d'octave du détecteur), le tracker est le tactus à la noire ;
                // sinon on applique le facteur d'unité au primary_bpm.
                $ab = null;
                if (is_array($a)) {
                    $primary = isset($a['primary_bpm']) && is_numeric($a['primary_bpm']) ? (float) $a['primary_bpm'] : null;
                    $tracker = isset($a['tracker_bpm']) && is_numeric($a['tracker_bpm']) ? (float) $a['tracker_bpm'] : null;
                    if ($primary !== null && $tracker !== null && $primary > 0 && abs($tracker - $primary) > 0.5 * max($tracker, $primary)) {
                        $ab = $tracker; // niveaux différents -> le tracker est à la noire
                    } elseif ($primary !== null) {
                        $ab = $primary * $this->beatFactor(is_array($a) ? ($a['beat_unit'] ?? '') : '');
                    } else {
                        $ab = $this->toBpm($a);
                    }
                } else {
                    $ab = $this->toBpm($a);
                }
                $eb = $this->toBpm($e);
                if ($ab === null || $eb === null) return $this->loose($a, $e);
                $eb *= $this->beatFactor(is_array($e) ? ($e['unite'] ?? '') : '');
                // Comparaison en BPM arrondis à l'entier (tolérance en BPM entiers).
                return abs((int) round($ab) - (int) round($eb)) <= (int) (self::TOLERANCE['4'] ?? 2.0);
            case '3': // mesure "4/4" — équivalences de notation : 12/8 == 6/8 (même organisation ternaire), fractions réduites
                $na = is_array($a) ? (($a['numerator'] ?? '?') . '/' . ($a['denominator'] ?? '?')) : $this->norm($a);
                return $this->meterKey($na) === $this->meterKey($e);
            case '5': // tonalité : équivalences FR/EN (Do majeur == C major == C) + modulations
                $na = is_array($a) ? trim(($a['tonic'] ?? '') . ' ' . ($a['mode'] ?? '')) : $this->norm($a);
                $ne = is_array($e) ? trim(($e['tonic'] ?? '') . ' ' . ($e['mode'] ?? '')) : $this->norm($e);
                $ka = $this->normKey($na);
                $ke = $this->normKey($ne);
                if ($ka === $ke) return true;
                // Mode absent d'un côté : comparer la tonique seule (C == Do majeur)
                $pa = preg_split('/\s+/', $ka) ?: [];
                $pe = preg_split('/\s+/', $ke) ?: [];
                if (($pa[0] ?? '') !== '' && ($pa[0] ?? '') === ($pe[0] ?? '')) return true;
                // Modulation déclarée côté expertise ("Mi majeur (modulation en Fa dièse majeur)") :
                // la tonalité de base doit apparaître dans la timeline LAB et la tonalité globale
                // (ou une fin de timeline) doit correspondre à la cible de modulation.
                if ($this->keyModulationMatch($a, $e)) return true;
                return false;
            case '6': // genre : recouvrement de tokens + familles de genre (alias déclaratifs du contrat)
                $flatA = [];
                $flat = function (mixed $x) use (&$flat, &$flatA): void {
                    if (is_array($x)) { foreach ($x as $v) $flat($v); }
                    elseif (is_scalar($x)) $flatA[] = $this->norm((string) $x);
                };
                $flat($a);
                $as = implode(' ', $flatA);
                $es = $this->norm(is_array($e) ? (string) json_encode($e) : (string) $e);
                $tok = function (string $s): array {
                    $t = [];
                    foreach (preg_split('/[^\p{L}\p{N}]+/u', $s) ?: [] as $w) {
                        $w = (string) $w;
                        if (mb_strlen($w) >= 4) $t[mb_strtolower($w)] = true;
                    }
                    return $t;
                };
                $ta = $tok($as); $te = $tok($es);
                foreach (array_keys($ta) as $w) { if (isset($te[$w])) return true; }
                // Familles de genre via les alias du contrat (déclaratif).
                $aliases = $this->genreAliases();
                $famOf = function (string $text) use ($aliases): array {
                    $t = mb_strtolower($text);
                    $out = [];
                    foreach ($aliases as $fam => $labels) {
                        foreach ($labels as $l) { if (str_contains($t, mb_strtolower((string) $l))) { $out[$fam] = true; break 2; } }
                    }
                    return $out;
                };
                $fa = $famOf($as); $fe = $famOf($es);
                foreach (array_keys($fa) as $f) { if (isset($fe[$f])) return true; }
                return false;
            case '7': // voix principale : comparer le sexe détecté (F0) avec le registre documenté
                $sex = null;
                if (is_array($a) && isset($a['pitch']['sex_hypothesis'])) {
                    $sex = mb_strtolower((string) $a['pitch']['sex_hypothesis']);
                } elseif (is_array($a) && isset($a['entries'])) {
                    // pas de lead détecté (pas de pitch) -> voix absente ou indéterminée
                    $sex = 'none';
                }
                $es = mb_strtolower($this->norm(is_array($e) ? (string) json_encode($e) : (string) $e));
                if (preg_match('/aucune|instrumental|sans voix/i', $es)) {
                    return $sex === 'none' || $sex === 'unknown';
                }
                $expSex = null;
                foreach (self::MALE_REGISTERS as $r) { if (str_contains($es, $r)) { $expSex = 'male'; break; } }
                if ($expSex === null) {
                    foreach (self::FEMALE_REGISTERS as $r) { if (str_contains($es, $r)) { $expSex = 'female'; break; } }
                }
                if ($expSex !== null && $sex !== null) return $sex === $expSex;
                // « Voix mixte » (préfixe normalisé rev #25) : accepte l'un ou l'autre sexe détecté.
                if (str_contains($es, 'voix mixte') && $sex !== null) return $sex === 'male' || $sex === 'female';
                return $this->loose($a, $e);
            default: // documentaires : comparaison souple insensible casse/accents
                return $this->loose($a, $e);
        }
    }

    /** Alias de familles de genre lus dans le contrat déclaratif (mise en cache statique). */
    private function genreAliases(): array
    {
        static $cache = null;
        if ($cache !== null) return $cache;
        $path = dirname(__DIR__, 2) . '/contracts/profile-projection.v1.json';
        $raw = is_file($path) ? (string) file_get_contents($path) : '';
        $j = $raw !== '' ? json_decode($raw, true) : null;
        $cache = is_array($j) && is_array($j['genre_aliases'] ?? null) ? $j['genre_aliases'] : [];
        return $cache;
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
        $v = str_replace(['dièse', 'diese', 'dies'], '#', $v);
        $v = str_replace(['bémol', 'bemol'], 'b', $v);
        $v = preg_replace('/\s+#/', '#', $v);
        return preg_replace('/\s+/', ' ', trim($v));
    }

    /**
     * Réconciliation d'une modulation déclarée côté expertise :
     * « Mi majeur (modulation en Fa dièse majeur) » matche une analyse dont la
     * timeline contient la tonalité de base (E major) et dont la tonalité globale
     * (ou une fin de timeline) correspond à la cible (F# major).
     */
    private function keyModulationMatch(mixed $a, mixed $e): bool
    {
        $es = is_array($e) ? trim(($e['tonic'] ?? '') . ' ' . ($e['mode'] ?? '')) : (string) $e;
        if (!preg_match('/modulat\w*\s+en\s+(.+)$/iu', $es, $m)) return false;
        $targetRaw = trim(preg_replace('/[).,\s]+$/u', '', $m[1]));
        $baseRaw = trim(preg_replace('/[(\[].*$/s', '', $es));
        $base = $this->normKey($baseRaw);
        $target = $this->normKey($targetRaw);
        if ($base === '' || $target === '') return false;
        $tonicOf = function (string $k): string {
            $p = preg_split('/\s+/', $k) ?: [];
            return $p[0] ?? '';
        };
        // Tonalités présentes côté analyse : globale + segments de timeline + changements.
        $analyseKeys = [];
        if (is_array($a)) {
            if (!empty($a['tonic'])) $analyseKeys[] = $this->normKey(trim($a['tonic'] . ' ' . ($a['mode'] ?? '')));
            if (!empty($a['modulation'])) $analyseKeys[] = $this->normKey((string) $a['modulation']);
            foreach ((array) ($a['timeline'] ?? []) as $seg) {
                if (is_array($seg) && !empty($seg['label'])) $analyseKeys[] = $this->normKey((string) $seg['label']);
            }
            foreach ((array) ($a['changes'] ?? []) as $ch) {
                if (is_array($ch)) {
                    if (!empty($ch['from'])) $analyseKeys[] = $this->normKey((string) $ch['from']);
                    if (!empty($ch['to'])) $analyseKeys[] = $this->normKey((string) $ch['to']);
                }
            }
        }
        $analyseTonic = $tonicOf((string) array_shift($analyseKeys) ?? '');
        $allTonic = array_map($tonicOf, $analyseKeys);
        $globalTonic = is_array($a) && !empty($a['tonic']) ? $tonicOf($this->normKey(trim($a['tonic'] . ' ' . ($a['mode'] ?? '')))) : '';
        // La base doit être une tonalité de l'analyse, et la cible la tonalité globale (ou une tonalité de fin).
        $hasBase = in_array($tonicOf($base), $allTonic, true) || $tonicOf($base) === $globalTonic;
        $hasTarget = in_array($tonicOf($target), $allTonic, true) || $tonicOf($target) === $globalTonic;
        return $hasBase && $hasTarget;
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
            foreach ($s as $x) { foreach (preg_split('/[^\p{L}\p{N}]+/u', (string) $x) ?: [] as $w) { $w = (string) $w; if (mb_strlen($w) >= 3) $t[$w] = true; } }
            return $t;
        };
        $ta = $tok($sa); $te = $tok($se);
        if ($ta && $te) {
            $inter = 0;
            foreach ($ta as $w => $_) {
                if (isset($te[$w])) { $inter++; continue; }
                foreach ($te as $v => $_) { if (mb_strlen((string) $w) >= 5 && levenshtein((string) $w, (string) $v) <= 1) { $inter++; continue 2; } }
            }
            $union = count($ta + $te);
            if ($union > 0 && $inter / $union >= 0.6) return true;
        }
        return false;
    }
}
