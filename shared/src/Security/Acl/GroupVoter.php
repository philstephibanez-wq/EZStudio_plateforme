<?php

declare(strict_types=1);

namespace Shared\Security\Acl;

use Shared\Domain\User\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Voter d'autorisation sur les groupes — portage à l'identique du legacy
 * (H:\EZScore\src\Security\Acl\GroupVoter.php).
 *
 * Sujet attendu : null pour GROUP_CREATE, sinon id (int) ou ligne (array) de
 * la table `user_groups`. Règles : ROLE_ADMIN = tout ; GROUP_CREATE = ROLE_EDITOR ;
 * view = tout membre ; edit/manage_members/manage_playlists = owner|manager ;
 * delete/delegate = owner.
 */
final class GroupVoter extends Voter
{
    private const OBJECT_PRIVILEGES = [
        AclPrivilege::GROUP_VIEW,
        AclPrivilege::GROUP_EDIT,
        AclPrivilege::GROUP_DELETE,
        AclPrivilege::GROUP_MANAGE_MEMBERS,
        AclPrivilege::GROUP_MANAGE_PLAYLISTS,
        AclPrivilege::GROUP_DELEGATE,
    ];

    public function __construct(
        private readonly LabAclDb $db,
        private readonly AccessDecisionManagerInterface $accessDecisionManager,
    ) {
    }

    protected function supports(string $attribute, mixed $subject): bool
    {
        if ($attribute === AclPrivilege::GROUP_CREATE) {
            return $subject === null;
        }
        return (is_int($subject) || is_array($subject)) && in_array($attribute, self::OBJECT_PRIVILEGES, true);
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
        if ($attribute === AclPrivilege::GROUP_CREATE) {
            return $this->accessDecisionManager->decide($token, ['ROLE_EDITOR']);
        }

        $groupId = is_int($subject) ? $subject : (is_array($subject) ? (int) ($subject['id'] ?? 0) : 0);
        if ($groupId <= 0) {
            return false;
        }
        try {
            $membership = $this->db->rowWhere('group_members', [
                'group_id' => $groupId,
                'user_id' => (int) $user->getId(),
            ]);
        } catch (\PDOException) {
            return false; // table group_members pas encore créée (#71)
        }
        if ($membership === null) {
            return false;
        }

        return match ($attribute) {
            AclPrivilege::GROUP_VIEW => true,
            AclPrivilege::GROUP_EDIT,
            AclPrivilege::GROUP_MANAGE_MEMBERS,
            AclPrivilege::GROUP_MANAGE_PLAYLISTS
                => in_array((string) ($membership['role'] ?? ''), ['owner', 'manager'], true),
            AclPrivilege::GROUP_DELETE,
            AclPrivilege::GROUP_DELEGATE
                => (string) ($membership['role'] ?? '') === 'owner',
            default => false,
        };
    }
}
