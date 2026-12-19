<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Rapprochement analyse (mesures/canonique) vs expertise (documentaire).
 * Verdict par item : bon (vert) | faux (rouge) | non_documente (orange) | non_fourni (gris).
 */
final class ProfileComparisonService
{
    private const TOLERANCE = ['2' => 2.0, '4' => 8.0]; // durée (s), tempo (BPM) — tolérance tempo à l'oreille humaine (~8 BPM / 8 %)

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
            if (is_array($o) && isset($o['item_id']) && (is_string($o['item_id']) || is_int($o['item_id']))) $exp[$o['item_id']] = $o;
        }
        $out = [];
        // 5a/5b : documentaires (capo, accordage) — jamais mesurés côté analyse (non_documente si absents).
        foreach (['1', '1a', '1b', '1c', '2', '3', '4', '5', '5a', '5b', '6', '7', '8', '9'] as $id) {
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
        // Item 2 : écart modéré = montage/édition différente du fichier analysé, pas une erreur.
        if ($id === '2' && is_numeric($a) && is_numeric($e) && $e > 0 && abs($a - $e) / $e <= 0.20) {
            return 'edition_differente';
        }
        return 'faux';
    }

    /**
     * Comparaison strictement typée : les deux côtés ont le MÊME type canonique
     * (cf. schéma profile-result.v1 + prompt expertise rev #26). Aucun cast.
     */
    private function equals(string $id, mixed $a, mixed $e): bool
    {
        switch ($id) {
            case '2': // durée : number (secondes) des deux côtés
                if (!is_int($a) && !is_float($a)) return false;
                if (!is_int($e) && !is_float($e)) return false;
                return abs($a - $e) <= max(self::TOLERANCE['2'], 0.05 * $a);
            case '3': // mesure : object {numerator, denominator} des deux côtés
                if (!is_array($a) || !is_array($e)) return false;
                $ka = $this->meterKey(($a['numerator'] ?? 0) . '/' . ($a['denominator'] ?? 0));
                $ke = $this->meterKey(($e['numerator'] ?? 0) . '/' . ($e['denominator'] ?? 0));
                if ($ka === $ke) return true;
                // Équivalence par NOMBRE DE TEMPS par mesure (et non par étiquette) :
                // 12/8 = 4 temps comme 4/4, 6/8 = 2 temps comme 2/4 -> bon.
                // En revanche 2/4 (2 temps, pair) vs 9/8 (3 temps, IMPAIR) reste faux :
                // la parité du nombre de temps est l'erreur la plus grave.
                return $this->beatsPerBar((int) ($a['numerator'] ?? 0), (int) ($a['denominator'] ?? 0))
                    === $this->beatsPerBar((int) ($e['numerator'] ?? 0), (int) ($e['denominator'] ?? 0));
            case '4': // tempo : object {bpm, unit, tracker_bpm} des deux côtés, ramené à la noire
                if (!is_array($a) || !is_array($e)) return false;
                $ab = $this->toQuarter($a);
                $eb = $this->toQuarter($e);
                if ($ab === null || $eb === null || $ab <= 0 || $eb <= 0) return false;
                if (abs((int) round($ab) - (int) round($eb)) <= (int) self::TOLERANCE['4']) return true;
                // Équivalence d'octave/subdivision : x2, x1/2, x3/2, x2/3, x3, x1/3 (même pulsation perçue).
                // Tolérance 8 % : couvre les imprécisions de tracking réelles (mesuré sur le corpus).
                $r = $ab / $eb;
                foreach ([2.0, 0.5, 1.5, 2.0 / 3.0, 3.0, 1.0 / 3.0] as $f) {
                    if (abs($r - $f) / $f <= 0.08) return true;
                }
                return false;
            case '5': // tonalité : object {tonic, mode, ...} des deux côtés (équivalences FR/EN + modulations)
                if (!is_array($a) || !is_array($e)) return false;
                $ka = $this->normKey(trim($a['tonic'] . ' ' . $a['mode']));
                $ke = $this->normKey(trim($e['tonic'] . ' ' . $e['mode']));
                if ($ka === $ke) return true;
                // Mode absent d'un côté : comparer la tonique seule (C == Do majeur)
                $pa = preg_split('/\s+/', $ka) ?: [];
                $pe = preg_split('/\s+/', $ke) ?: [];
                if (($pa[0] ?? '') !== '' && ($pa[0] ?? '') === ($pe[0] ?? '')) return true;
                // Équivalence enharmonique : même classe de hauteur (D# == Mib) + même mode.
                $pca = $this->pitchClass($pa[0] ?? '');
                $pce = $this->pitchClass($pe[0] ?? '');
                $modeA = end($pa) ?: '';
                $modeE = end($pe) ?: '';
                if ($pca !== null && $pca === $pce && ($modeA === $modeE || $modeA === '' || $modeE === '')) return true;
                // Tonalité relative : majeur X et mineur de X-3 demi-tons partagent la même armure.
                if ($pca !== null && $pce !== null && $modeA !== '' && $modeE !== '' && $modeA !== $modeE
                    && in_array($modeA, ['major', 'minor'], true) && in_array($modeE, ['major', 'minor'], true)
                    && ((($pca - $pce + 12) % 12) === 3 || (($pce - $pca + 12) % 12) === 3)) {
                    return true;
                }
                // La modulation déclarée côté analyse peut être la tonalité globale cherchée.
                if (is_array($a) && is_string($a['modulation'] ?? null) && $a['modulation'] !== '') {
                    if ($this->normKey(trim($a['modulation'])) === $ke) return true;
                    $pm = preg_split('/\\s+/', $this->normKey(trim($a['modulation']))) ?: [];
                    if (($pm[0] ?? '') !== '' && $this->pitchClass($pm[0]) !== null && $this->pitchClass($pm[0]) === $pce
                        && (($pm[1] ?? '') === $modeE || $modeE === '')) return true;
                }
                if ($this->keyModulationMatch($a, $e)) return true;
                return false;
            case '6': // genre : array<string> des deux côtés (tokens + familles via alias du contrat)
                if (!is_array($a) || !is_array($e)) return false;
                $as = implode(' ', $a);
                $es = implode(' ', $e);
                $tok = function (string $s): array {
                    $t = [];
                    foreach (preg_split('/[^\p{L}\p{N}]+/u', $s) ?: [] as $w) {
                        if (mb_strlen($w) >= 4) $t[mb_strtolower($w)] = true;
                    }
                    return $t;
                };
                $ta = $tok($as); $te = $tok($es);
                foreach (array_keys($ta) as $w) { if (isset($te[$w])) return true; }
                $aliases = $this->genreAliases();
                $famOf = function (string $text) use ($aliases): array {
                    $t = mb_strtolower($text);
                    $out = [];
                    foreach ($aliases as $fam => $labels) {
                        foreach ($labels as $l) { if (str_contains($t, mb_strtolower($l))) { $out[$fam] = true; break 2; } }
                    }
                    return $out;
                };
                $fa = $famOf($as); $fe = $famOf($es);
                foreach (array_keys($fa) as $f) { if (isset($fe[$f])) return true; }
                return false;
            case '7': // voix principale : string des deux côtés (préfixe normalisé « Voix d'homme (…) » etc.)
                if (!is_string($a) || !is_string($e)) return false;
                $as = $this->norm($a);
                $es = $this->norm($e);
                if (preg_match('/aucune|instrumental|sans voix/i', $es)) {
                    return preg_match('/aucune|instrumental|sans voix/i', $as) === 1;
                }
                $sexOf = static function (string $s): ?string {
                    if (str_contains($s, 'voix d\'homme') || str_contains($s, 'male') || str_contains($s, 'masculin')) return 'male';
                    if (str_contains($s, 'voix de femme') || str_contains($s, 'female') || str_contains($s, 'féminin') || str_contains($s, 'féminine')) return 'female';
                    if (str_contains($s, 'voix mixte')) return 'mixte';
                    return null;
                };
                $sa = $sexOf($as); $se = $sexOf($es);
                if ($sa === null || $se === null) return $this->loose($a, $e);
                if ($se === 'mixte') return $sa === 'male' || $sa === 'female' || $sa === 'mixte';
                return $sa === $se;
            case '8': case '9': // array<string> des deux côtés
                if (!is_array($a) || !is_array($e)) return false;
                return $this->loose($a, $e);
            default: // 1, 1a, 1b, 1c : documentaires (objet / array<string> des deux côtés)
                return $this->loose($a, $e);
        }
    }

    /** BPM ramené à la noire depuis un objet {bpm, unit, tracker_bpm} (mêmes clés des deux côtés). */
    private function toQuarter(array $v): ?float
    {
        $bpm = isset($v['bpm']) && is_numeric($v['bpm']) ? $v['bpm'] : null;
        $tracker = isset($v['tracker_bpm']) && is_numeric($v['tracker_bpm']) ? $v['tracker_bpm'] : null;
        $unit = is_string($v['unit'] ?? null) ? $v['unit'] : '';
        if ($bpm !== null && $tracker !== null && $bpm > 0 && abs($tracker - $bpm) > 0.5 * max($tracker, $bpm)) {
            return $tracker; // niveaux différents (erreur d'octave) -> le tracker est à la noire
        }
        if ($bpm !== null) return $bpm * $this->beatFactor($unit);
        return $tracker !== null ? $tracker * $this->beatFactor($unit) : null;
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
    /** Nombre de temps par mesure : n/4 -> n temps ; n/8 ternaire -> n/3 (6/8=2, 9/8=3, 12/8=4). */
    private function beatsPerBar(int $n, int $d): int
    {
        if ($d === 8 && $n % 3 === 0) return intdiv($n, 3);
        return $n;
    }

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

    private function norm(string $v): string
    {
        return mb_strtolower(trim($v));
    }

    /** Classe de hauteur (0-11) d'une note normalisée anglaise (c, c#, db, d, ...). */
    private function pitchClass(string $note): ?int
    {
        if (preg_match('/^([a-g])(#|b)?$/', trim($note), $m) !== 1) return null;
        $base = ['c' => 0, 'd' => 2, 'e' => 4, 'f' => 5, 'g' => 7, 'a' => 9, 'b' => 11][strtolower($m[1])];
        if (($m[2] ?? '') === '#') $base += 1;
        if (($m[2] ?? '') === 'b') $base -= 1;
        return (($base % 12) + 12) % 12;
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
        $v = preg_replace('/\s+(#|b)(?=\s|$)/u', '$1', $v);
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
        if (!is_array($e) || !is_string($e['tonic'] ?? null)) return false;
        $es = trim($e['tonic'] . ' ' . ($e['mode'] ?? ''));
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
            if (is_string($a['tonic'] ?? null) && $a['tonic'] !== '') $analyseKeys[] = $this->normKey(trim($a['tonic'] . ' ' . ($a['mode'] ?? '')));
            if (is_string($a['modulation'] ?? null) && $a['modulation'] !== '') $analyseKeys[] = $this->normKey($a['modulation']);
            foreach ((array) ($a['timeline'] ?? []) as $seg) {
                if (is_array($seg) && is_string($seg['label'] ?? null) && $seg['label'] !== '') $analyseKeys[] = $this->normKey($seg['label']);
            }
            foreach ((array) ($a['changes'] ?? []) as $ch) {
                if (is_array($ch)) {
                    if (is_string($ch['from'] ?? null) && $ch['from'] !== '') $analyseKeys[] = $this->normKey($ch['from']);
                    if (is_string($ch['to'] ?? null) && $ch['to'] !== '') $analyseKeys[] = $this->normKey($ch['to']);
                }
            }
        }
        $analyseTonic = $tonicOf(array_shift($analyseKeys) ?? '');
        $allTonic = array_map($tonicOf, $analyseKeys);
        $globalTonic = is_array($a) && is_string($a['tonic'] ?? null) ? $tonicOf($this->normKey(trim($a['tonic'] . ' ' . ($a['mode'] ?? '')))) : '';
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
        $sa = []; foreach ($aa as $x) { foreach ($flat($x) as $s) { if (is_string($s)) $sa[] = $this->norm($s); } }
        $se = []; foreach ($ee as $y) { foreach ($flat($y) as $s) { if (is_string($s)) $se[] = $this->norm($s); } }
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

    /**
     * Carte song_id => nombre de verdicts « faux » sur la DERNIÈRE comparaison
     * persistée du morceau (tous runs confondus, la plus récente).
     * Sert au pictogramme d'alerte dans le catalogue.
     * @return array<int, int>
     */
    public function latestFauxCounts(Database $db): array
    {
        $rows = $db->pdo()->query(
            "SELECT song_id, verdicts_json FROM profile_comparisons c
             WHERE rowid = (SELECT MAX(rowid) FROM profile_comparisons c2 WHERE c2.song_id = c.song_id)"
        )->fetchAll(\PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) {
            $v = json_decode((string) $r['verdicts_json'], true);
            if (!is_array($v)) {
                continue;
            }
            $n = 0;
            foreach ($v as $item) {
                if (($item['verdict'] ?? null) === 'faux') {
                    $n++;
                }
            }
            if ($n > 0) {
                $map[(int) $r['song_id']] = $n;
            }
        }

        return $map;
    }

    /**
     * Candidats « TOUT RAPPROCHER » : chansons (dernier id par hash audio) ayant un run
     * PROFILE terminé ET une expertise persistée (jsonl non vide), avec pour chacune
     * le run d'analyse retenu et le run d'expertise retenu (indépendance analyse × expertise).
     * @return list<array{song:int, run:int, expertise_run:int}>
     */
    public function rapprochementCandidates(Database $db): array
    {
        $rows = $db->pdo()->query(<<<'SQL'
            SELECT s.id AS song,
                   (SELECT MAX(r.id) FROM scientific_runs r
                     WHERE r.song_id = s.id AND r.item = 'profile' AND r.state = 'done') AS run,
                   (SELECT g.source_run_id FROM profile_gemini_results g
                     WHERE g.song_id = s.id AND g.jsonl <> ''
                     ORDER BY g.rowid DESC LIMIT 1) AS expertise_run
            FROM songs s
            WHERE s.id = (SELECT MAX(id) FROM songs WHERE audio_sha256 = s.audio_sha256)
              AND EXISTS (SELECT 1 FROM scientific_runs r2
                            WHERE r2.song_id = s.id AND r2.item = 'profile' AND r2.state = 'done')
              AND EXISTS (SELECT 1 FROM profile_gemini_results g2
                            WHERE g2.song_id = s.id AND g2.jsonl <> '')
            ORDER BY s.title COLLATE NOCASE, s.artist COLLATE NOCASE, s.id
            SQL)->fetchAll(\PDO::FETCH_ASSOC);

        $out = [];
        foreach ($rows as $r) {
            $out[] = ['song' => (int) $r['song'], 'run' => (int) $r['run'], 'expertise_run' => (int) $r['expertise_run']];
        }

        return $out;
    }

    /**
     * Chansons éligibles au rapprochement (run PROFILE done + expertise persistée) mais
     * SANS aucune comparaison persistée pour leur dernier run : carte song_id => true.
     * Sert à l'indicateur rouge « rapprochement non effectué » dans le catalogue.
     * @return array<int, true>
     */
    public function missingRapprochements(Database $db): array
    {
        $rows = $db->pdo()->query(<<<'SQL'
            SELECT s.id AS song,
                   (SELECT MAX(r.id) FROM scientific_runs r
                     WHERE r.song_id = s.id AND r.item = 'profile' AND r.state = 'done') AS run
            FROM songs s
            WHERE s.id = (SELECT MAX(id) FROM songs WHERE audio_sha256 = s.audio_sha256)
              AND EXISTS (SELECT 1 FROM scientific_runs r2
                            WHERE r2.song_id = s.id AND r2.item = 'profile' AND r2.state = 'done')
              AND EXISTS (SELECT 1 FROM profile_gemini_results g2
                            WHERE g2.song_id = s.id AND g2.jsonl <> '')
            SQL)->fetchAll(\PDO::FETCH_ASSOC);
        $map = [];
        foreach ($rows as $r) {
            $song = (int) $r['song'];
            $run = (int) $r['run'];
            $st = $db->pdo()->prepare('SELECT 1 FROM profile_comparisons WHERE song_id=? AND source_run_id=? LIMIT 1');
            $st->execute([$song, $run]);
            if (!$st->fetchColumn()) {
                $map[$song] = true;
            }
        }

        return $map;
    }

    /**
     * Statut de rapprochement par chanson pour le catalogue :
     * 'done' (comparaison persistée pour le dernier run terminé), 'running'/'queued'
     * (job profile_rapprochement actif dans la FIFO), sinon 'none' (à rapprocher).
     *
     * @param array<int, string|null> $queueStates song => état FIFO (waiting/progressing/cancelling)
     * @return array<int, string>
     */
    public function catalogueRapprochementStates(Database $db, array $queueStates): array
    {
        $rows = $db->pdo()->query(<<<'SQL'
            SELECT s.id AS song,
                   (SELECT MAX(r.id) FROM scientific_runs r
                     WHERE r.song_id = s.id AND r.item = 'profile' AND r.state = 'done') AS run
            FROM songs s
            WHERE s.id = (SELECT MAX(id) FROM songs WHERE audio_sha256 = s.audio_sha256)
              AND EXISTS (SELECT 1 FROM scientific_runs r2
                            WHERE r2.song_id = s.id AND r2.item = 'profile' AND r2.state = 'done')
            SQL)->fetchAll(\PDO::FETCH_ASSOC);
        $map = [];
        $st = $db->pdo()->prepare('SELECT 1 FROM profile_comparisons WHERE song_id=? AND source_run_id=? LIMIT 1');
        foreach ($rows as $r) {
            $song = (int) $r['song'];
            $run = (int) $r['run'];
            $st->execute([$song, $run]);
            if ($st->fetchColumn()) { $map[$song] = 'done'; continue; }
            $q = $queueStates[$song] ?? null;
            $map[$song] = $q === 'progressing' ? 'running' : ($q !== null ? 'queued' : 'none');
        }
        return $map;
    }

    /**
     * Rapprochement automatique analyse (run) × expertise (même run) : calcule compare()
     * et persiste dans profile_comparisons. Appelé après chaque expertise persistée
     * (déclenchement automatique) et par le bouton « Rapprocher ».
     * AUCUN fallback cross-run : l'expertise doit appartenir au run demandé.
     *
     * @return array<string, array{verdict: string, analyse: mixed, expertise: mixed}>
     */
    public function computeAndPersist(Database $db, int $songId, int $runId): array
    {
        return $this->computeAndPersistCross($db, $songId, $runId, $runId);
    }

    /**
     * Rapprochement croisé : analyse du run $runId × expertise persistée du run
     * $expertiseRunId (indépendants — n'importe quelle paire est valide).
     */
    public function computeAndPersistCross(Database $db, int $songId, int $runId, int $expertiseRunId): array
    {
        $items = $this->canonicalItems($db, $runId);
        if (!$items) {
            throw new \RuntimeException('Résultat canonique indisponible.');
        }
        $st = $db->pdo()->prepare(
            "SELECT jsonl FROM profile_gemini_results WHERE song_id=? AND source_run_id=? AND jsonl<>'' ORDER BY rowid DESC LIMIT 1"
        );
        $st->execute([$songId, $expertiseRunId]);
        $jsonl = $st->fetchColumn();
        if (!is_string($jsonl) || $jsonl === '') {
            throw new \RuntimeException('Aucune expertise disponible pour ce run.');
        }
        $result = $this->compare($items, $jsonl);
        $up = $db->pdo()->prepare(
            "INSERT OR REPLACE INTO profile_comparisons(song_id, source_run_id, model, verdicts_json, created_at) VALUES(?,?,?,?,?)"
        );
        $up->execute([$songId, $runId, 'gemini', json_encode($result, JSON_UNESCAPED_UNICODE), gmdate('c')]);

        return $result;
    }

    /** Items canoniques du run profile via le script partagé read-profile-result.py. */
    private function canonicalItems(Database $db, int $runId): ?array
    {
        $root = dirname(__DIR__, 2);
        $python = (string) (getenv('EZSTUDIO_PROFILE_PYTHON') ?: ($_SERVER['EZSTUDIO_PROFILE_PYTHON'] ?? '') ?: 'H:/Python/pythoncore-3.14-64/python.exe');
        $script = $root . '/scripts/read-profile-result.py';
        if (!is_file($script)) {
            return null;
        }
        $cmd = escapeshellarg($python) . ' -B ' . escapeshellarg($script) . ' --database ' . escapeshellarg($db->path()) . ' --run-id ' . (int) $runId;
        $out = @shell_exec($cmd);
        $d = is_string($out) ? json_decode($out, true) : null;

        return is_array($d) && ($d['schema'] ?? null) === 'ezstudio.profile.result.v1' ? ($d['items'] ?? null) : null;
    }
}
