<?php

declare(strict_types=1);

namespace Shared\Security;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\Security\Http\Event\LogoutEvent;

/**
 * Après déconnexion (orchestrator, lab, apex) : retour à la page d'accueil
 * publique ezscore de la plateforme, quel que soit l'hôte de déconnexion.
 */
#[AsEventListener(event: LogoutEvent::class, method: 'onLogout')]
final class ApexLogoutSuccessHandler
{
    public function onLogout(LogoutEvent $event): void
    {
        $event->setResponse(new RedirectResponse('https://ezstudio.local:8000/'));
    }

    public function __invoke(LogoutEvent $event): void
    {
        $this->onLogout($event);
    }
}
