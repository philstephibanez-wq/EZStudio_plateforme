<?php

declare(strict_types=1);

namespace Shared\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;

/**
 * Handoff de session one-shot : après un login SSO sur le loopback (127.0.0.1/localhost),
 * le cookie de session ne peut pas suivre sur un autre domaine (le navigateur rejette
 * Domain=.ezstudio.local depuis 127.0.0.1). On passe donc par un token one-shot en query
 * (?ezs_handoff=...) qui adopte l'ID de session existant — les sessions sont des fichiers
 * partagés (var/sessions), donc la session est réellement partagée entre les hôtes.
 * Priorité 1023 : après maintenance (1024), avant la sécurité.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 1023)]
final class SessionHandoffSubscriber
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $token = $event->getRequest()->query->get('ezs_handoff');
        if (!is_string($token) || preg_match('/^[a-f0-9]{32}$/', $token) !== 1) {
            return;
        }
        $file = $this->projectDir . '/var/sessions/handoff_' . $token;
        if (!is_file($file)) {
            return;
        }
        $sid = trim((string) file_get_contents($file));
        @unlink($file);
        if ($sid !== '' && preg_match('/^[a-zA-Z0-9,-]{1,128}$/', $sid) === 1) {
            $event->getRequest()->getSession()->setId($sid);
        }
    }
}
