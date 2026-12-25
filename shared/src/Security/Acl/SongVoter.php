<?php

declare(strict_types=1);

namespace Shared\Security\Acl;

use Shared\Domain\User\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Voter d'autorisation sur les morceaux — portage du legacy
 * (H:\EZScore\src\Security\Acl\SongVoter.php) adapté au schéma plateforme.
 *
 * Sujet attendu : id (int) ou ligne (array) de la table `songs` (EZS_Lab.sqlite).
 * Règles : ROLE_ADMIN = tout ; SONG_VIEW = true (le catalogue plateforme est
 * public en lecture, comme le legacy pour les morceaux publiés) ; SONG_EDIT /
 * SONG_PUBLISH / SONG_REPLACE_AUDIO = ROLE_ADMIN (les songs plateforme n'ont pas
 * encore de owner_id — à affiner quand l'ownership des morceaux arrivera).
 */
final class SongVoter extends Voter
{
    private const SUPPORTED = [
        AclPrivilege::SONG_VIEW,
        AclPrivilege::SONG_EDIT,
        AclPrivilege::SONG_PUBLISH,
        AclPrivilege::SONG_REPLACE_AUDIO,
    ];

    public function __construct(
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (is_int($subject) || is_array($subject)) && in_array($attribute, self::SUPPORTED, true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?\Symfony\Component\Security\Core\Authorization\Voter\Vote $vote = null): bool
    {
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }
        if ($attribute === AclPrivilege::SONG_VIEW) {
            return true; // catalogue public (équivalent legacy : morceau publié visible de tous)
        }
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }
        return false; // édition des morceaux : pas de owner côté plateforme pour l'instant
    }
}
