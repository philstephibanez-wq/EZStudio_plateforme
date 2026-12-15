<?php

declare(strict_types=1);

namespace EZSLab\Twig;

use EZSLab\Service\LabProductVersion;
use Twig\Extension\AbstractExtension;
use Twig\Extension\GlobalsInterface;
use Twig\TwigFunction;

/**
 * Expose the canonical product version, independently from the Git revision.
 * Fournit aussi asset_v(path) : URL d'asset avec ?v=<mtime du fichier>, pour que toute
 * modification CSS/JS soit servie sans cache navigateur.
 */
final class LabVersionExtension extends AbstractExtension implements GlobalsInterface
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('asset_v', $this->assetV(...)),
        ];
    }

    public function assetV(string $path): string
    {
        $file = dirname(__DIR__, 4) . '/public/' . ltrim($path, '/');
        $v = is_file($file) ? (int) @filemtime($file) : 0;

        return '/' . ltrim($path, '/') . '?v=' . $v;
    }

    public function getGlobals(): array
    {
        $path = dirname(__DIR__, 2) . DIRECTORY_SEPARATOR . 'VERSION';
        $raw = file_get_contents($path);
        if ($raw === false) {
            throw new \RuntimeException('lab_version_unreadable');
        }
        $version = trim($raw);
        // EZS version: release + letter(s) + optional numeric fix, without parentheses.
        // Example: 1.5a0, 1.5a1, 1.5a; pre-existing release names remain accepted.
        if (!LabProductVersion::isValid($version)) {
            throw new \RuntimeException('lab_version_invalid');
        }

        return ['lab_version' => $version];
    }
}
