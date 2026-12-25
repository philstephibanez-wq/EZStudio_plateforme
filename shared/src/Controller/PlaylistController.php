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
 * Playlists côté front ezscore plateforme — portage du legacy
 * (H:\EZScore\src\Controller\PlaylistController.php) avec ACL par voter
 * (Shared\Security\Acl\PlaylistVoter, privilèges PLAYLIST_*). Rendu serveur.
 */
final class PlaylistController extends AbstractController
{
    #[Route('/playlists', name: 'app_playlists', methods: ['GET', 'POST'])]
    public function index(Request $request, AclStore $store): Response
    {
        $user = $this->getUser();
        if ($user === null) {
            return new RedirectResponse($this->generateUrl('app_landing'));
        }
        $userId = (int) $user->getId();

        if ($request->isMethod('POST')) {
            $name = trim((string) $request->request->get('name', ''));
            $description = trim((string) $request->request->get('description', ''));
            $public = ($this->isGranted('ROLE_EDITOR') || $this->isGranted('ROLE_ADMIN'))
                && $request->request->get('public') === '1';
            if ($name === '' || !$this->isCsrfTokenValid('playlist_create', (string) $request->request->get('_token'))) {
                return new Response('Nom requis ou jeton CSRF invalide.', 400);
            }
            $id = $store->createPlaylist($userId, $name, $description, $public);
            return new RedirectResponse($this->generateUrl('app_playlist_show', ['id' => $id]));
        }

        return $this->render('@shared/playlists/index.html.twig', [
            'playlists' => $store->playlistsVisibleTo($userId),
            'can_create' => true,
            'can_publish' => $this->isGranted('ROLE_EDITOR') || $this->isGranted('ROLE_ADMIN'),
        ]);
    }

    #[Route('/playlists/{id<\d+>}', name: 'app_playlist_show', methods: ['GET'])]
    public function show(int $id, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::PLAYLIST_VIEW, $id);
        $playlist = $store->playlist($id);
        if ($playlist === null) {
            throw $this->createNotFoundException();
        }
        $userId = (int) $this->getUser()->getId();
        return $this->render('@shared/playlists/show.html.twig', [
            'playlist' => $playlist,
            'items' => $store->playlistItems($id),
            'can_edit' => $this->isGranted(AclPrivilege::PLAYLIST_EDIT, $id),
            'can_add_song' => $this->isGranted(AclPrivilege::PLAYLIST_ADD_SONG, $id),
            'can_remove_song' => $this->isGranted(AclPrivilege::PLAYLIST_REMOVE_SONG, $id),
            'is_owner' => (int) $playlist['owner_id'] === $userId,
        ]);
    }

    #[Route('/playlists/{id<\d+>}/update', name: 'app_playlist_update', methods: ['POST'])]
    public function update(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::PLAYLIST_EDIT, $id);
        $name = trim((string) $request->request->get('name', ''));
        if ($name === '' || !$this->isCsrfTokenValid('playlist_update_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Nom requis ou jeton CSRF invalide.', 400);
        }
        $public = ($this->isGranted('ROLE_EDITOR') || $this->isGranted('ROLE_ADMIN'))
            && $request->request->get('public') === '1';
        $store->updatePlaylist($id, $name, trim((string) $request->request->get('description', '')), $public);
        return new RedirectResponse($this->generateUrl('app_playlist_show', ['id' => $id]));
    }

    #[Route('/playlists/{id<\d+>}/delete', name: 'app_playlist_delete', methods: ['POST'])]
    public function delete(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::PLAYLIST_DELETE, $id);
        if (!$this->isCsrfTokenValid('playlist_delete_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        $store->deletePlaylist($id);
        return new RedirectResponse($this->generateUrl('app_playlists'));
    }

    #[Route('/playlists/{id<\d+>}/songs/bulk-add', name: 'app_playlist_songs_bulk_add', methods: ['POST'])]
    public function songsBulkAdd(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::PLAYLIST_ADD_SONG, $id);
        if (!$this->isCsrfTokenValid('playlist_songs_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        $userId = (int) $this->getUser()->getId();
        $added = 0;
        foreach ((array) $request->request->all('songs') as $songId) {
            if ($store->addSongToPlaylist($id, (int) $songId, $userId)) {
                ++$added;
            }
        }
        return new RedirectResponse($this->generateUrl('app_playlist_show', ['id' => $id]) . '?added=' . $added);
    }

    #[Route('/playlists/{id<\d+>}/songs/bulk-remove', name: 'app_playlist_songs_bulk_remove', methods: ['POST'])]
    public function songsBulkRemove(int $id, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::PLAYLIST_REMOVE_SONG, $id);
        if (!$this->isCsrfTokenValid('playlist_songs_' . $id, (string) $request->request->get('_token'))) {
            return new Response('Jeton CSRF invalide.', 400);
        }
        foreach ((array) $request->request->all('songs') as $songId) {
            $store->removeSongFromPlaylist($id, (int) $songId);
        }
        return new RedirectResponse($this->generateUrl('app_playlist_show', ['id' => $id]));
    }

    #[Route('/playlists/{playlistId<\d+>}/songs/{itemId<\d+>}/move', name: 'app_playlist_song_move', methods: ['POST'])]
    public function songMove(int $playlistId, int $itemId, Request $request, AclStore $store): Response
    {
        $this->denyAccessUnlessGranted(AclPrivilege::PLAYLIST_REORDER, $playlistId);
        $to = max(0, (int) $request->request->get('to', 0));
        $store->moveSong($playlistId, $itemId, $to);
        return new RedirectResponse($this->generateUrl('app_playlist_show', ['id' => $playlistId]));
    }
}
