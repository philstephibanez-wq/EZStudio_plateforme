<?php

declare(strict_types=1);

namespace Shared\Controller;

use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;
use Symfony\Component\Security\Http\Authentication\AuthenticationUtils;

/**
 * Login / SSO partagé de la plateforme (form_login + Google OAuth2).
 */
final class AuthController extends AbstractController
{
    public function __construct(
        private readonly string $googleStartUrl = '',
    ) {
    }

    #[Route('/login', name: 'app_login', methods: ['GET', 'POST'])]
    public function login(AuthenticationUtils $authUtils): Response
    {
        if ($this->getUser() !== null) {
            // Même logique que RoleBasedAuthSuccessHandler : admin → backoffice, autres → catalogue.
            $target = $this->isGranted('ROLE_ADMIN') ? 'ezs_v2_infrastructure_page' : 'app_catalog';
            return new RedirectResponse($this->generateUrl($target));
        }
        return $this->render('@shared/security/login.html.twig', [
            'error' => $authUtils->getLastAuthenticationError(),
            'last_username' => $authUtils->getLastUsername(),
            'google_start_url' => $this->googleStartUrl,
        ]);
    }

    #[Route('/connect/google', name: 'connect_google_start')]
    public function connectGoogle(ClientRegistry $clients): RedirectResponse
    {
        return $clients->getClient('google_main')->redirect(['openid', 'email', 'profile'], []);
    }

    #[Route('/connect/google/check', name: 'connect_google_check')]
    public function connectGoogleCheck(): Response
    {
        // Jamais appelé : l'authenticator GoogleAuthenticator intercepte cette route.
        throw $this->createNotFoundException();
    }

    #[Route('/logout', name: 'app_logout')]
    public function logout(): void
    {
        // intercepté par le firewall
    }
}
