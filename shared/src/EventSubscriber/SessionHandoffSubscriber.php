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
 * Priorité 64 : APRÈS le session_listener (128, qui attache la session à la requête),
 * AVANT le firewall (8). Si on tournait avant 128, hasSession() serait faux et le
 * setId serait perdu.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 64)]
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
            $request = $event->getRequest();
            // Nécessite lazy:false sur le firewall cible : la session est attachée à la
            // requête dès le départ. On adopte l'ID puis on démarre la session pour que
            // le cookie PHPSESSID soit émis dans la réponse (sinon la redirection partirait
            // sans cookie et le noyau cible ne reconnaîtrait pas la session).
            if ($request->hasSession()) {
                $session = $request->getSession();
                $session->setId($sid);
                if (!$session->isStarted()) {
                    $session->start();
                }
            }
        }
    }
}
