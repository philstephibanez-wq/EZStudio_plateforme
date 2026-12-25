<?php

declare(strict_types=1);

namespace Shared\Security\Acl;

use Shared\Domain\User\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Voter d'autorisation sur les playlists — portage à l'identique du legacy
 * (H:\EZScore\src\Security\Acl\PlaylistVoter.php).
 *
 * Sujet attendu : id (int) de la playlist ou ligne (array) de la table `playlists`.
 * Règles : ROLE_ADMIN = tout ; PLAYLIST_VIEW = publique || owner || invitation
 * acceptée || membre d'un groupe lié ; édition/suppression/ajout/retrait/
 * réordonnancement/invitation/révocation = owner uniquement.
 */
final class PlaylistVoter extends Voter
{
    private const SUPPORTED = [
        AclPrivilege::PLAYLIST_VIEW,
        AclPrivilege::PLAYLIST_EDIT,
        AclPrivilege::PLAYLIST_DELETE,
        AclPrivilege::PLAYLIST_ADD_SONG,
        AclPrivilege::PLAYLIST_REMOVE_SONG,
        AclPrivilege::PLAYLIST_REORDER,
        AclPrivilege::PLAYLIST_INVITE,
        AclPrivilege::PLAYLIST_REVOKE_SHARE,
    ];

    public function __construct(
        private readonly LabAclDb $db,
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        return (is_int($subject) || is_array($subject)) && in_array($attribute, self::SUPPORTED, true);
    }

    protected function voteOnAttribute(string $attribute, mixed $subject, TokenInterface $token, ?\Symfony\Component\Security\Core\Authorization\Voter\Vote $vote = null): bool
    {
        $user = $token->getUser();
        if (!$user instanceof User) {
            return false;
        }
        if ($this->accessDecisionManager->decide($token, ['ROLE_ADMIN'])) {
            return true;
        }

        $playlist = $this->playlistRow($subject);
        if ($playlist === null) {
            return false;
        }

        return match ($attribute) {
            AclPrivilege::PLAYLIST_VIEW => $this->canView($playlist, $user),
            AclPrivilege::PLAYLIST_EDIT,
            AclPrivilege::PLAYLIST_DELETE,
            AclPrivilege::PLAYLIST_ADD_SONG,
            AclPrivilege::PLAYLIST_REMOVE_SONG,
            AclPrivilege::PLAYLIST_REORDER,
            AclPrivilege::PLAYLIST_INVITE,
            AclPrivilege::PLAYLIST_REVOKE_SHARE
                => (int) ($playlist['owner_id'] ?? 0) === (int) $user->getId(),
            default => false,
        };
    }

    /** @param array|int $subject */
    private function playlistRow(mixed $subject): ?array
    {
        try {
            return is_int($subject)
                ? $this->db->rowById('playlists', $subject)
                : (is_array($subject) ? $subject : null);
        } catch (\PDOException) {
            return null; // table playlists pas encore créée (#70)
        }
    }

    private function canView(array $playlist, User $user): bool
    {
        if ((int) ($playlist['public'] ?? 0) === 1 || (int) ($playlist['owner_id'] ?? 0) === (int) $user->getId()) {
            return true;
        }
        try {
            // invitation acceptée
            if ($this->db->rowWhere('playlist_invitations', [
                'playlist_id' => (int) $playlist['id'],
                'user_id' => (int) $user->getId(),
                'status' => 'accepted',
            ]) !== null) {
                return true;
            }
            // membre d'un groupe lié à la playlist
            foreach ($this->db->rowsWhere('playlist_groups', ['playlist_id' => (int) $playlist['id']]) as $link) {
                if ($this->db->rowWhere('group_members', [
                    'group_id' => (int) $link['group_id'],
                    'user_id' => (int) $user->getId(),
                ]) !== null) {
                    return true;
                }
            }
        } catch (\PDOException) {
            return false;
        }
        return false;
    }
}
