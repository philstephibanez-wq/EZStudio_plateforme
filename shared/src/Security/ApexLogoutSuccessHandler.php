<?php

declare(strict_types=1);

namespace Shared\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Après déconnexion (orchestrator, lab, apex) : retour à la page d'accueil
 * publique de la plateforme (ezs.url.dev, dérivée de EZS_PUBLIC_DOMAIN),
 * quel que soit l'hôte de déconnexion.
 */
#[AsEventListener(event: LogoutEvent::class, method: 'onLogout')]
final class ApexLogoutSuccessHandler
{
    public function __construct(
        #[Autowire('%ezs.url.dev%')] private readonly string $apexUrl,
    ) {
    }

    public function onLogout(LogoutEvent $event): void
    {
        $event->setResponse(new RedirectResponse(rtrim($this->apexUrl, '/') . '/'));
    }

    public function __invoke(LogoutEvent $event): void
    {
        $this->onLogout($event);
    }
}
