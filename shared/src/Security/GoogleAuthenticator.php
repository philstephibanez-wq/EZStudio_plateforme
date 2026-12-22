<?php

declare(strict_types=1);

namespace Shared\Security;

use Doctrine\ORM\EntityManagerInterface;
use KnpU\OAuth2ClientBundle\Client\ClientRegistry;
use KnpU\OAuth2ClientBundle\Security\Authenticator\OAuth2Authenticator;
use League\OAuth2\Client\Provider\GoogleUser;
use Shared\Domain\User\UserRepository;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Generator\UrlGeneratorInterface;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;

/**
 * Authentificateur OAuth2 Google (SSO) — porté depuis EZScore legacy.
 * Rattache le profil Google au compte local (googleSub puis email),
 * renseigne googleSub/avatar manquants, refuse les comptes inconnus/inactifs.
 */
final class GoogleAuthenticator extends OAuth2Authenticator
{
    public function __construct(
        private readonly ClientRegistry $clients,
        private readonly UserRepository $users,
        private readonly EntityManagerInterface $em,
        private readonly UrlGeneratorInterface $urls,
        private readonly RoleBasedAuthSuccessHandler $successHandler,
    ) {
    }

    public function supports(Request $request): ?bool
    {
        return $request->attributes->get('_route') === 'connect_google_check';
    }

    public function authenticate(Request $request): Passport
    {
        $client = $this->clients->getClient('google_main');
        $accessToken = $this->fetchAccessToken($client);

        /** @var GoogleUser $googleUser */
        $googleUser = $client->fetchUserFromToken($accessToken);

        $email = mb_strtolower(trim((string) $googleUser->getEmail()));
        $sub = (string) $googleUser->getId();
        $avatar = method_exists($googleUser, 'getAvatar') ? (string) $googleUser->getAvatar() : null;
        $name = (string) ($googleUser->getName() ?: $email);

        $user = $this->users->findByGoogleSub($sub) ?? $this->users->findByEmail($email);

        if ($user === null) {
            throw new CustomUserMessageAuthenticationException('Aucun compte EZStudio associé à ce compte Google.');
        }
        if (!$user->isActive()) {
            throw new CustomUserMessageAuthenticationException('Compte désactivé.');
        }

        if ($user->getGoogleSub() === null) { $user->setGoogleSub($sub); }
        if ($user->getAvatarUrl() === null && $avatar !== null && $avatar !== '') { $user->setAvatarUrl($avatar); }
        if (trim($user->getDisplayName()) === '') { $user->setDisplayName($name); }
        $this->em->flush();

        return new SelfValidatingPassport(new UserBadge($user->getUserIdentifier()));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        // Délègue au handler partagé (redirection par rôle + handoff loopback)
        return $this->successHandler->handle($request, $token);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): ?Response
    {
        $request->getSession()->set('_security.auth_error', $exception->getMessage());
        return new RedirectResponse($this->urls->generate('app_login'));
    }
}
