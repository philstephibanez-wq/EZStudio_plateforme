<?php

declare(strict_types=1);

namespace EZSLab\Twig;

use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Affiche la notation alternative d'une tonalité : « Do majeur » -> « C major »
 * et inversement. Filtre key_alt : renvoie la notation opposée si elle diffère.
 */
final class KeyNotationExtension extends AbstractExtension
{
    private const FR2EN = ['do' => 'C', 'ré' => 'D', 're' => 'D', 'mi' => 'E', 'fa' => 'F', 'sol' => 'G', 'la' => 'A', 'si' => 'B'];
    private const EN2FR = ['C' => 'Do', 'D' => 'Ré', 'E' => 'Mi', 'F' => 'Fa', 'G' => 'Sol', 'A' => 'La', 'B' => 'Si'];

    public function getFilters(): array
    {
        return [
            new TwigFilter('key_alt', $this->alt(...)),
            new TwigFilter('key_symbol', $this->symbol(...)),
        ];
    }

    /**
     * Notation compacte d'accord : « Si mineur » -> « Bm », « Do majeur » -> « C »,
     * « B minor » -> « Bm ». Si aucune note reconnue, renvoie l'entrée telle quelle.
     */
    public function symbol(string $label): string
    {
        return self::toSymbol($label);
    }

    public static function toSymbol(string $label): string
    {
        $lower = mb_strtolower(trim($label));
        $sym = null;
        foreach (self::FR2EN as $fr => $en) {
            $candidate = preg_replace('/\b' . preg_quote($fr, '/') . '\b/u', $en, $lower, 1, $count);
            if ($count > 0 && $candidate !== null) {
                $sym = $candidate;
                break;
            }
        }
        $sym ??= $lower;
        $mode = '';
        if (preg_match('/\b(majeur|major)\b/u', $sym)) {
            $mode = '';
        } elseif (preg_match('/\b(mineur|minor)\b/u', $sym)) {
            $mode = 'm';
        }
        $sym = trim((string) preg_replace('/\b(majeur|major|mineur|minor)\b/u', '', $sym));
        $sym = (string) preg_replace('/\s+/', ' ', $sym);
        if ($sym === '') return trim($label);
        return strtoupper(mb_substr($sym, 0, 1)) . mb_substr($sym, 1) . $mode;
    }

    public function alt(string $label): string
    {
        $v = trim($label);
        $lower = mb_strtolower($v);
        foreach (self::FR2EN as $fr => $en) {
            $candidate = preg_replace('/\b' . preg_quote($fr, '/') . '\b/u', $en, $lower, 1, $count);
            if ($count > 0 && $candidate !== $lower) {
                $candidate = str_replace(['majeur', 'major'], 'major', $candidate);
                $candidate = str_replace(['mineur', 'minor'], 'minor', $candidate);
                return $candidate;
            }
        }
        foreach (self::EN2FR as $en => $fr) {
            $candidate = preg_replace('/\b' . preg_quote($en, '/') . '\b/', $fr, $v, 1, $count);
            if ($count > 0 && $candidate !== $v) {
                $candidate = str_ireplace(['major', 'minor'], ['majeur', 'mineur'], $candidate);
                return $candidate;
            }
        }
        return $v;
    }
}
