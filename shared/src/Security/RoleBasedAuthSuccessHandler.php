<?php

declare(strict_types=1);

namespace Shared\Security;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Http\Authentication\AuthenticationSuccessHandlerInterface;

/**
 * Redirection post-login par rôle :
 * - ROLE_ADMIN -> ezs.admin_home_url (orchestrator)
 * - autres     -> app_home de l'hôte courant (front ezscore en public)
 * Sur loopback (127.0.0.1/localhost), ajoute un handoff one-shot de la session vers le
 * domaine public (EZS_PUBLIC_DOMAIN, ex. *.ezscore.local) : le cookie de session ne
 * peut pas quitter le loopback.
 */
final class RoleBasedAuthSuccessHandler implements AuthenticationSuccessHandlerInterface
{
    public function __construct(
        private readonly string $adminHomeUrl,
        private readonly UrlGeneratorInterface $urls,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
        #[Autowire('%ezs.public_domain%')] private readonly string $publicDomain = 'ezstudio.local',
        #[Autowire('%ezs.url.orchestrator%')] private readonly string $orchestratorUrl = 'https://orchestrator.ezstudio.local:8000',
    ) {
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token): Response
    {

        return $this->handle($request, $token);
    }

    public function handle(Request $request, TokenInterface $token): Response
    {

        $target = in_array('ROLE_ADMIN', $token->getRoleNames(), true)
            ? $this->adminHomeUrl
            : '/catalogue';

        // Cookie de session host-only : une cible absolue vers un autre hôte
        // du domaine public perdrait la session -> boucle login. On relativise
        // la cible quand elle pointe vers le même domaine partagé.
        $domain = preg_quote($this->publicDomain, '#');
        if (preg_match('#^https?://([^/:]+\.' . $domain . ')(:\d+)?(/.*)$#i', $target, $m)) {
            $target = $m[3];
        }

        $host = strtolower($request->getHost());
        $isLoopback = in_array($host, ['127.0.0.1', 'localhost'], true) || str_ends_with($host, '.localhost');
        if ($isLoopback && $target !== '') {

            $session = $request->getSession();
            $sid = $session->getId();
            $token = bin2hex(random_bytes(16));
            $dir = $this->projectDir . '/var/sessions';
            if (!is_dir($dir)) {

                @mkdir($dir, 0777, true);
            }
            @file_put_contents($dir . '/handoff_' . $token, $sid);
            // Redirige vers le domaine partagé (même port) avec le token one-shot
            $target = (string) preg_replace('#^https?://(127\.0\.0\.1|localhost)(:\d+)?#i', rtrim($this->orchestratorUrl, '/'), $target);
            $sep = str_contains($target, '?') ? '&' : '?';
            $target .= $sep . 'ezs_handoff=' . $token;
        }

        return new RedirectResponse($target);
    }
}
