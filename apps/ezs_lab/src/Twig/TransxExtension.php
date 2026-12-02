<?php

declare(strict_types=1);

namespace EZSLab\Twig;

use Symfony\Contracts\Translation\TranslatorInterface;
use Twig\Extension\AbstractExtension;
use Twig\TwigFilter;

/**
 * Filtre transx : traduction avec fallback visible.
 * Si la cle manque dans le catalogue, affiche ">>cle<<" en rouge au lieu du brut.
 */
final class TransxExtension extends AbstractExtension
{
    public function __construct(private readonly TranslatorInterface $translator) {}

    public function getFilters(): array
    {
        $safe = ['is_safe' => ['html']];
        return [new TwigFilter('transx', $this->transx(...), $safe)];
    }

    public function transx(string $id, array $parameters = [], ?string $domain = null, ?string $locale = null): string
    {
        $out = $this->translator->trans($id, $parameters, $domain, $locale);
        if ($out === $id) {
            return '<span class="i18n-missing" style="color:#dc2626;font-weight:700" title="traduction manquante">&gt;&gt;' . htmlspecialchars($id, ENT_QUOTES) . '&lt;&lt;</span>';
        }
        return $out;
    }
}
