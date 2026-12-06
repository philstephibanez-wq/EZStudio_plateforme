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
        return [new TwigFilter('key_alt', $this->alt(...))];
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
