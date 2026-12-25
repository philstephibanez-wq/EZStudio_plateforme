<?php

declare(strict_types=1);

namespace Shared\Security\Acl;

/**
 * Catalogue des privilèges ACL de la plateforme — portage à l'identique du legacy
 * EZScore (H:\EZScore\src\Security\Acl\AclPrivilege.php, lecture seule).
 *
 * Rôle dans la chaîne de sécurité : constantes d'attributs transmises aux voters
 * (voir shared/src/Security/Acl/*Voter.php) via isGranted() pour décider de
 * l'autorisation sur les playlists, groupes, événements et morceaux.
 *
 * Le constructeur privé empêche l'instanciation : classe utilitaire.
 */
final class AclPrivilege
{
    private function __construct() {}

    /** Privilèges applicables aux playlists (voir PlaylistVoter) */
    public const PLAYLIST_VIEW = 'PLAYLIST_VIEW';
    public const PLAYLIST_EDIT = 'PLAYLIST_EDIT';
    public const PLAYLIST_DELETE = 'PLAYLIST_DELETE';
    public const PLAYLIST_ADD_SONG = 'PLAYLIST_ADD_SONG';
    public const PLAYLIST_REMOVE_SONG = 'PLAYLIST_REMOVE_SONG';
    public const PLAYLIST_REORDER = 'PLAYLIST_REORDER';
    public const PLAYLIST_INVITE = 'PLAYLIST_INVITE';
    public const PLAYLIST_REVOKE_SHARE = 'PLAYLIST_REVOKE_SHARE';

    /** Privilèges applicables aux groupes (voir GroupVoter) */
    public const GROUP_CREATE = 'GROUP_CREATE';
    public const GROUP_VIEW = 'GROUP_VIEW';
    public const GROUP_EDIT = 'GROUP_EDIT';
    public const GROUP_DELETE = 'GROUP_DELETE';
    public const GROUP_MANAGE_MEMBERS = 'GROUP_MANAGE_MEMBERS';
    public const GROUP_MANAGE_PLAYLISTS = 'GROUP_MANAGE_PLAYLISTS';
    public const GROUP_DELEGATE = 'GROUP_DELEGATE';

    /** Privilèges applicables aux événements (voir EventVoter) */
    public const EVENT_VIEW = 'EVENT_VIEW';
    public const EVENT_MANAGE = 'EVENT_MANAGE';
    public const EVENT_INVITE = 'EVENT_INVITE';

    /** Privilèges applicables aux morceaux (voir SongVoter) */
    public const SONG_VIEW = 'SONG_VIEW';
    public const SONG_EDIT = 'SONG_EDIT';
    public const SONG_PUBLISH = 'SONG_PUBLISH';
    public const SONG_REPLACE_AUDIO = 'SONG_REPLACE_AUDIO';
}
