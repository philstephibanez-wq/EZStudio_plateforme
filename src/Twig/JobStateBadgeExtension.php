<?php

declare(strict_types=1);

namespace App\Twig;

use App\Queue\JobStateBadge;
use Twig\Extension\AbstractExtension;
use Twig\TwigFunction;

/**
 * Fonction Twig UNIQUE pour le rendu des badges d'état des jobs :
 * {{ job_state_badge('progressing')|raw }} — même rendu admin et lab.
 */
final class JobStateBadgeExtension extends AbstractExtension
{
    public function getFunctions(): array
    {
        return [
            new TwigFunction('job_state', [JobStateBadge::class, 'map']),
            new TwigFunction('job_state_badge', [JobStateBadge::class, 'render']),
        ];
    }
}
