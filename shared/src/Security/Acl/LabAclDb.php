<?php

declare(strict_types=1);

namespace Shared\Security\Acl;

/**
 * Accès PDO lecture seule aux tables ACL (playlists, groupes, invitations...)
 * stockées dans EZS_Lab.sqlite à côté des songs.
 *
 * Tant que les tables n'existent pas encore (features #70/#71), toute requête
 * lève une exception que les voters convertissent en refus (false).
 */
final class LabAclDb
{
    public function __construct(
        private readonly string $dbPath,
    ) {
    }

    public function pdo(): \PDO
    {
        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    /** Ligne d'une table par id, ou null. Lève PDOException si la table n'existe pas. */
    public function rowById(string $table, int $id): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $table . ' WHERE id = :id LIMIT 1');
        $stmt->execute([':id' => $id]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** Première ligne remplissant des critères, ou null. */
    public function rowWhere(string $table, array $criteria): ?array
    {
        $cols = [];
        $params = [];
        foreach ($criteria as $col => $val) {
            $cols[] = $col . ' = :' . $col;
            $params[':' . $col] = $val;
        }
        $stmt = $this->pdo()->prepare('SELECT * FROM ' . $table . ' WHERE ' . implode(' AND ', $cols) . ' LIMIT 1');
        $stmt->execute($params);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    /** Toutes les lignes remplissant des critères. */
    public function rowsWhere(string $table, array $criteria): array
    {
        $cols = [];
        $params = [];
        foreach ($criteria as $col => $val) {
            $cols[] = $col . ' = :' . $col;
            $params[':' . $col] = $val;
        }
        $sql = 'SELECT * FROM ' . $table . (count($cols) ? ' WHERE ' . implode(' AND ', $cols) : '');
        $stmt = $this->pdo()->prepare($sql);
        $stmt->execute($params);
        return $stmt->fetchAll(\PDO::FETCH_ASSOC) ?: [];
    }
}
