<?php

declare(strict_types=1);

namespace Shared\Controller;

use Shared\Security\Acl\AclPrivilege;
use Shared\Service\AclStore;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Groupes côté front ezscore plateforme — portage du legacy
 * (H:\EZScore\src\Controller\GroupController.php) avec ACL par voter
 * (Shared\Security\Acl\GroupVoter, privilèges GROUP_*). Rendu serveur.
 */
final class GroupController extends AbstractController
{
    #[Route('/groups', name: 'app_groups', methods: ['GET', 'POST'])]
    public function index(Request $request, AclStore $store): Response
    {
        $user = $this->getUser();
        if ($user === null) {
            return new RedirectResponse($this->generateUrl('app_landing'));
        }
        $userId = (int) $user->getId();

        if ($request->isMethod('POST')) {
            // GROUP_CREATE (sujet null) = ROLE_EDITOR, comme le legacy
            $this->denyAccessUnlessGranted(AclPrivilege::GROUP_CREATE, null);
            $name = trim((string) $request->request->get('name', ''));
            if ($name === '' || !$this->isCsrfTokenValid('group_create', (string) $request->request->get('_token'))) {
                return new Response('Nom requis ou jeton CSRF invalide.', 400);
            }
            $id = $store->createGroup($userId, $name, trim((string) $request->request->get('description', '')));
            return new RedirectResponse($this->generateUrl('app_group_show', ['id' => $id]));
        }

        return $this->render('@shared/groups/index.html.twig', [
            'groups' => $store->groupsForUser($userId),
            'can_create' => $this->isGranted(AclPrivilege::GROUP_CREATE, null),
        ]);
    }

    #[Route('/groups/{id<\d+>}', name: 'app_group_show', methods: ['GET'])]
    public function show(int $id, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_VIEW, $id);
        $group = $store->group($id);
        if ($group === null) {
            throw $this->createNotFoundException();
        }
        return $this->render('@shared/groups/show.html.twig', [
            'group' => $group,
            'members' => $store->membersOf($id),
            'playlists' => $store->groupPlaylists($id),
            'can_edit' => $this->isGranted(AclPrivilege::GROUP_EDIT, $id),
            'can_manage_members' => $this->isGranted(AclPrivilege::GROUP_MANAGE_MEMBERS, $id),
            'can_delete' => $this->isGranted(AclPrivilege::GROUP_DELETE, $id),
        ]);
    }

    #[Route('/groups/{id<\d+>}/update', name: 'app_group_update', methods: ['POST'])]
    public function update(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_EDIT, $id);
        $name = trim((string) $request->request->get('name', ''));
        if ($name === '' || !$this->isCsrfTokenValid('group_update_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Nom requis ou jeton CSRF invalide.', 400);
        }
        $store->updateGroup($id, $name, trim((string) $request->request->get('description', '')));
        return new RedirectResponse($this->generateUrl('app_group_show', ['id' => $id]));
    }

    #[Route('/groups/{id<\d+>}/delete', name: 'app_group_delete', methods: ['POST'])]
    public function delete(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_DELETE, $id);
        if (!$this->isCsrfTokenValid('group_delete_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        $store->deleteGroup($id);
        return new RedirectResponse($this->generateUrl('app_groups'));
    }

    #[Route('/groups/{id<\d+>}/members', name: 'app_group_member_add', methods: ['POST'])]
    public function memberAdd(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_MANAGE_MEMBERS, $id);
        if (!$this->isCsrfTokenValid('group_members_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        $email = (string) $request->request->get('email', '');
        $targetId = $store->userIdByEmail($email);
        if ($targetId === null) {
            return new Response('Utilisateur inconnu.', 400);
        }
        $role = in_array((string) $request->request->get('role', 'member'), ['member', 'manager'], true)
            ? (string) $request->request->get('role', 'member') : 'member';
        $store->addMember($id, $targetId, $role);
        return new RedirectResponse($this->generateUrl('app_group_show', ['id' => $id]));
    }

    #[Route('/groups/{groupId<\d+>}/members/{memberId<\d+>}/delete', name: 'app_group_member_delete', methods: ['POST'])]
    public function memberDelete(int $groupId, int $memberId, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_MANAGE_MEMBERS, $groupId);
        if (!$this->isCsrfTokenValid('group_members_' . $groupId, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        $store->removeMember($groupId, $memberId);
        return new RedirectResponse($this->generateUrl('app_group_show', ['id' => $groupId]));
    }

    #[Route('/groups/{groupId<\d+>}/members/{memberId<\d+>}/role', name: 'app_group_member_role', methods: ['POST'])]
    public function memberRole(int $groupId, int $memberId, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_MANAGE_MEMBERS, $groupId);
        $role = (string) $request->request->get('role', 'member');
        if (!in_array($role, ['owner', 'manager', 'member'], true)) {
            return new Response('Rôle invalide.', 400);
        }
        if (!$this->isCsrfTokenValid('group_member_role_' . $memberId, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        $store->setMemberRole($groupId, $memberId, $role);
        return new RedirectResponse($this->generateUrl('app_group_show', ['id' => $groupId]));
    }

    #[Route('/groups/{id<\d+>}/playlists/bulk-add', name: 'app_group_playlists_bulk_add', methods: ['POST'])]
    public function playlistsBulkAdd(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_MANAGE_PLAYLISTS, $id);
        if (!$this->isCsrfTokenValid('group_playlists_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        $userId = (int) $this->getUser()->getId();
        foreach ((array) $request->request->all('playlists') as $pid) {
            $store->linkPlaylistToGroup((int) $pid, $id, $userId);
        }
        return new RedirectResponse($this->generateUrl('app_group_show', ['id' => $id]));
    }

    #[Route('/groups/{id<\d+>}/playlists/bulk-remove', name: 'app_group_playlists_bulk_remove', methods: ['POST'])]
    public function playlistsBulkRemove(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::GROUP_MANAGE_PLAYLISTS, $id);
        if (!$this->isCsrfTokenValid('group_playlists_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        foreach ((array) $request->request->all('playlists') as $pid) {
            $store->unlinkPlaylistFromGroup((int) $pid, $id);
        }
        return new RedirectResponse($this->generateUrl('app_group_show', ['id' => $id]));
    }
}
