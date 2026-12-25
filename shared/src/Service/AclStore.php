<?php

declare(strict_types=1);

namespace Shared\Service;

use PDO;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * Stockage des playlists / groupes / invitations côté front ezscore plateforme.
 * Tables dans EZS_Lab.sqlite (à côté des songs), créées à la volée (idempotent).
 * owner_id / user_id / created_by = id users de EZS_Orchestrator.sqlite.
 */
final class AclStore
{
    private ?PDO $pdo = null;

    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    public function pdo(): PDO
    {
        if ($this->pdo === null) {
            $this->pdo = new PDO('sqlite:' . $this->projectDir . '/data/databases/EZS_Lab.sqlite');
            $this->pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $this->ensureSchema();
        }
        return $this->pdo;
    }

    public function ensureSchema(): void
    {
        $this->pdo()->exec("CREATE TABLE IF NOT EXISTS user_groups(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            name TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            created_by INTEGER NOT NULL,
            created_at TEXT NOT NULL
        )");
        $this->pdo()->exec("CREATE TABLE IF NOT EXISTS group_members(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            group_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            role TEXT NOT NULL DEFAULT 'member',
            added_at TEXT NOT NULL,
            UNIQUE(group_id, user_id)
        )");
        $this->pdo()->exec("CREATE TABLE IF NOT EXISTS playlists(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            owner_id INTEGER NOT NULL,
            created_by INTEGER NOT NULL,
            name TEXT NOT NULL,
            description TEXT NOT NULL DEFAULT '',
            public INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL
        )");
        $this->pdo()->exec("CREATE TABLE IF NOT EXISTS playlist_items(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            playlist_id INTEGER NOT NULL,
            song_id INTEGER NOT NULL,
            added_by INTEGER NOT NULL,
            position INTEGER NOT NULL DEFAULT 0,
            created_at TEXT NOT NULL,
            UNIQUE(playlist_id, song_id)
        )");
        $this->pdo()->exec("CREATE TABLE IF NOT EXISTS playlist_groups(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            playlist_id INTEGER NOT NULL,
            group_id INTEGER NOT NULL,
            added_by INTEGER NOT NULL,
            created_at TEXT NOT NULL,
            UNIQUE(playlist_id, group_id)
        )");
        $this->pdo()->exec("CREATE TABLE IF NOT EXISTS playlist_invitations(
            id INTEGER PRIMARY KEY AUTOINCREMENT,
            playlist_id INTEGER NOT NULL,
            user_id INTEGER NOT NULL,
            status TEXT NOT NULL DEFAULT 'pending',
            created_at TEXT NOT NULL
        )");
    }

    // ---- playlists ----

    public function playlistsVisibleTo(int $userId): array
    {
        // owned + publiques + liées à un groupe dont l'user est membre + invitation acceptée
        $sql = "SELECT p.*,
                (p.owner_id = :u) AS is_owner,
                EXISTS(SELECT 1 FROM playlist_groups pg JOIN group_members gm ON gm.group_id = pg.group_id AND gm.user_id = :u WHERE pg.playlist_id = p.id) AS via_group,
                EXISTS(SELECT 1 FROM playlist_invitations pi WHERE pi.playlist_id = p.id AND pi.user_id = :u2 AND pi.status = 'accepted') AS via_invite
                FROM playlists p
                WHERE p.owner_id = :u3 OR p.public = 1
                   OR EXISTS(SELECT 1 FROM playlist_groups pg JOIN group_members gm ON gm.group_id = pg.group_id AND gm.user_id = :u4 WHERE pg.playlist_id = p.id)
                   OR EXISTS(SELECT 1 FROM playlist_invitations pi WHERE pi.playlist_id = p.id AND pi.user_id = :u5 AND pi.status = 'accepted')
                ORDER BY p.name COLLATE NOCASE";
        $st = $this->pdo()->prepare($sql);
        $st->execute([':u' => $userId, ':u2' => $userId, ':u3' => $userId, ':u4' => $userId, ':u5' => $userId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function playlist(int $id): ?array
    {
        $st = $this->pdo()->prepare('SELECT * FROM playlists WHERE id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    public function createPlaylist(int $ownerId, string $name, string $description, bool $public): int
    {
        $st = $this->pdo()->prepare('INSERT INTO playlists(owner_id, created_by, name, description, public, created_at) VALUES(?,?,?,?,?,?)');
        $st->execute([$ownerId, $ownerId, $name, $description, $public ? 1 : 0, gmdate('c')]);
        return (int) $this->pdo()->lastInsertId();
    }

    public function updatePlaylist(int $id, string $name, string $description, bool $public): void
    {
        $st = $this->pdo()->prepare('UPDATE playlists SET name=?, description=?, public=? WHERE id=?');
        $st->execute([$name, $description, $public ? 1 : 0, $id]);
    }

    public function deletePlaylist(int $id): void
    {
        $pdo = $this->pdo();
        foreach (['playlist_items', 'playlist_groups', 'playlist_invitations'] as $t) {
            $pdo->prepare("DELETE FROM $t WHERE playlist_id = ?")->execute([$id]);
        }
        $pdo->prepare('DELETE FROM playlists WHERE id = ?')->execute([$id]);
    }

    public function playlistItems(int $playlistId): array
    {
        $st = $this->pdo()->prepare('SELECT pi.*, s.title, s.artist, s.audio_sha256 FROM playlist_items pi JOIN songs s ON s.id = pi.song_id WHERE pi.playlist_id = ? ORDER BY pi.position, pi.id');
        $st->execute([$playlistId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function addSongToPlaylist(int $playlistId, int $songId, int $userId): bool
    {
        $song = $this->pdo()->prepare('SELECT id FROM songs WHERE id = ?');
        $song->execute([$songId]);
        if (!$song->fetchColumn()) {
            return false;
        }
        $pos = $this->pdo()->prepare('SELECT COALESCE(MAX(position), -1) + 1 FROM playlist_items WHERE playlist_id = ?');
        $pos->execute([$playlistId]);
        $st = $this->pdo()->prepare('INSERT OR IGNORE INTO playlist_items(playlist_id, song_id, added_by, position, created_at) VALUES(?,?,?,?,?)');
        $st->execute([$playlistId, $songId, $userId, (int) $pos->fetchColumn(), gmdate('c')]);
        return true;
    }

    public function removeSongFromPlaylist(int $playlistId, int $songId): void
    {
        $this->pdo()->prepare('DELETE FROM playlist_items WHERE playlist_id = ? AND song_id = ?')->execute([$playlistId, $songId]);
    }

    public function moveSong(int $playlistId, int $itemId, int $toPosition): void
    {
        $this->pdo()->prepare('UPDATE playlist_items SET position = ? WHERE id = ? AND playlist_id = ?')->execute([$toPosition, $itemId, $playlistId]);
    }

    // ---- groupes ----

    public function groupsForUser(int $userId): array
    {
        $st = $this->pdo()->prepare('SELECT g.*, gm.role AS my_role FROM user_groups g JOIN group_members gm ON gm.group_id = g.id AND gm.user_id = ? ORDER BY g.name COLLATE NOCASE');
        $st->execute([$userId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function allGroups(): array
    {
        return $this->pdo()->query('SELECT * FROM user_groups ORDER BY name COLLATE NOCASE')->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function group(int $id): ?array
    {
        $st = $this->pdo()->prepare('SELECT * FROM user_groups WHERE id = :id');
        $st->execute([':id' => $id]);
        $r = $st->fetch(PDO::FETCH_ASSOC);
        return is_array($r) ? $r : null;
    }

    public function createGroup(int $userId, string $name, string $description): int
    {
        $pdo = $this->pdo();
        $st = $pdo->prepare('INSERT INTO user_groups(name, description, created_by, created_at) VALUES(?,?,?,?)');
        $st->execute([$name, $description, $userId, gmdate('c')]);
        $id = (int) $pdo->lastInsertId();
        $pdo->prepare('INSERT INTO group_members(group_id, user_id, role, added_at) VALUES(?,?,?,?)')->execute([$id, $userId, 'owner', gmdate('c')]);
        return $id;
    }

    public function updateGroup(int $id, string $name, string $description): void
    {
        $this->pdo()->prepare('UPDATE user_groups SET name=?, description=? WHERE id=?')->execute([$name, $description, $id]);
    }

    public function deleteGroup(int $id): void
    {
        $pdo = $this->pdo();
        $pdo->prepare('DELETE FROM playlist_groups WHERE group_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM group_members WHERE group_id = ?')->execute([$id]);
        $pdo->prepare('DELETE FROM user_groups WHERE id = ?')->execute([$id]);
    }

    public function membersOf(int $groupId): array
    {
        $st = $this->pdo()->prepare('SELECT gm.*, u.email, u.display_name FROM group_members gm LEFT JOIN users u ON u.id = gm.user_id WHERE gm.group_id = ? ORDER BY gm.role, gm.id');
        $st->execute([$groupId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function addMember(int $groupId, int $userId, string $role = 'member'): void
    {
        $st = $this->pdo()->prepare('INSERT OR IGNORE INTO group_members(group_id, user_id, role, added_at) VALUES(?,?,?,?)');
        $st->execute([$groupId, $userId, $role, gmdate('c')]);
    }

    public function removeMember(int $groupId, int $memberId): void
    {
        $this->pdo()->prepare('DELETE FROM group_members WHERE id = ? AND group_id = ?')->execute([$memberId, $groupId]);
    }

    public function setMemberRole(int $groupId, int $memberId, string $role): void
    {
        $this->pdo()->prepare('UPDATE group_members SET role = ? WHERE id = ? AND group_id = ?')->execute([$role, $memberId, $groupId]);
    }

    public function userIdByEmail(string $email): ?int
    {
        $pdo = new PDO('sqlite:' . $this->projectDir . '/data/databases/EZS_Orchestrator.sqlite');
        $st = $pdo->prepare('SELECT id FROM users WHERE email = ?');
        $st->execute([mb_strtolower(trim($email))]);
        $id = $st->fetchColumn();
        return $id === false ? null : (int) $id;
    }

    public function groupPlaylists(int $groupId): array
    {
        $st = $this->pdo()->prepare('SELECT p.* FROM playlists p JOIN playlist_groups pg ON pg.playlist_id = p.id WHERE pg.group_id = ? ORDER BY p.name COLLATE NOCASE');
        $st->execute([$groupId]);
        return $st->fetchAll(PDO::FETCH_ASSOC) ?: [];
    }

    public function linkPlaylistToGroup(int $playlistId, int $groupId, int $userId): void
    {
        $this->pdo()->prepare('INSERT OR IGNORE INTO playlist_groups(playlist_id, group_id, added_by, created_at) VALUES(?,?,?,?)')
            ->execute([$playlistId, $groupId, $userId, gmdate('c')]);
    }

    public function unlinkPlaylistFromGroup(int $playlistId, int $groupId): void
    {
        $this->pdo()->prepare('DELETE FROM playlist_groups WHERE playlist_id = ? AND group_id = ?')->execute([$playlistId, $groupId]);
    }
}
