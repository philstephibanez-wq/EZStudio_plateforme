<?php

declare(strict_types=1);

namespace Shared\Security\Acl;

use Shared\Domain\User\User;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Authorization\AccessDecisionManagerInterface;
use Symfony\Component\Security\Core\Authorization\Voter\Voter;

/**
 * Voter d'autorisation sur les événements — portage à l'identique du legacy
 * (H:\EZScore\src\Security\Acl\EventVoter.php).
 *
 * Sujet attendu : id (int) ou ligne (array) de la table `events` (future).
 * Règles : ROLE_ADMIN = tout ; EVENT_VIEW = créateur || participant || membre
 * du groupe lié (brouillon = créateur uniquement) ; EVENT_MANAGE / EVENT_INVITE
 * = créateur || membre owner/manager du groupe lié.
 */
final class EventVoter extends Voter
{
    private const SUPPORTED = [
        AclPrivilege::EVENT_VIEW,
        AclPrivilege::EVENT_MANAGE,
        AclPrivilege::EVENT_INVITE,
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

        try {
            $event = is_int($subject) ? $this->db->rowById('events', $subject) : (is_array($subject) ? $subject : null);
        } catch (\PDOException) {
            return false; // table events pas encore créée
        }
        if ($event === null) {
            return false;
        }

        $creator = (int) ($event['created_by'] ?? 0) === (int) $user->getId();
        if ((string) ($event['status'] ?? '') === 'draft' && !$creator) {
            return false;
        }

        if ($attribute === AclPrivilege::EVENT_VIEW) {
            if ($creator) {
                return true;
            }
            if ($this->db->rowWhere('event_participants', [
                'event_id' => (int) $event['id'],
                'user_id' => (int) $user->getId(),
            ]) !== null) {
                return true;
            }
            $groupId = (int) ($event['group_id'] ?? 0);
            if ($groupId > 0) {
                return $this->db->rowWhere('group_members', [
                    'group_id' => $groupId,
                    'user_id' => (int) $user->getId(),
                ]) !== null;
            }
            return false;
        }

        // EVENT_MANAGE / EVENT_INVITE
        if ($creator) {
            return true;
        }
        $groupId = (int) ($event['group_id'] ?? 0);
        if ($groupId > 0) {
            $membership = $this->db->rowWhere('group_members', [
                'group_id' => $groupId,
                'user_id' => (int) $user->getId(),
            ]);
            if ($membership !== null) {
                return in_array((string) ($membership['role'] ?? ''), ['owner', 'manager'], true);
            }
        }
        return false;
    }
}
