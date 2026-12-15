<?php

declare(strict_types=1);

namespace EZSLab\Twig;

use EZSLab\Service\CoverService;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * URL de pochette avec cache-buster (?v=mtime) : fonction Twig cover_url(hash).
 * Renvoie null si aucune cover — le template n'affiche alors aucun <img>.
 */
final class CoverExtension extends AbstractExtension
{
    public function __construct(private readonly CoverService $covers)
    {
    }

    public function getFunctions(): array
    {
        return [
            new TwigFunction('cover_url', $this->url(...)),
        ];
    }

    public function url(string $audioHash): ?string
    {
        $info = $this->covers->coverInfo($audioHash);
        if ($info === null) {
            return null;
        }
        $hash = CoverService::sanitizeHash($audioHash) ?? '';

        return '/uploads/covers/' . $hash . '.' . $info['ext'] . '?v=' . $info['v'];
    }
}
