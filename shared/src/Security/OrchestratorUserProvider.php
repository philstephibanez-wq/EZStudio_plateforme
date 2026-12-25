<?php

declare(strict_types=1);

namespace Shared\Security;

use Shared\Domain\User\User;
use Symfony\Component\Security\Core\Exception\UserNotFoundException;
use Symfony\Component\Security\Core\User\UserInterface;
use Symfony\Component\Security\Core\User\UserProviderInterface;

/**
 * UserProvider qui lit les comptes directement (PDO/SQLite) dans la base de
 * l'orchestrator — source de vérité unique des utilisateurs de la plateforme.
 *
 * Pourquoi pas le provider entity de Doctrine : chaque noyau a sa propre connexion
 * Doctrine (lab pointe sur EZS_Lab.sqlite) et le refresh du token de session
 * échouait ("Username could not be found") dès qu'on changeait d'hôte
 * (ezstudio.local -> lab.ezstudio.local). Ici, quel que soit le noyau, les comptes
 * sont toujours relus depuis EZS_Orchestrator.sqlite.
 */
final class OrchestratorUserProvider implements UserProviderInterface
{
    public function __construct(
        private readonly string $dbPath,
    ) {
    }

    private function pdo(): \PDO
    {
        $pdo = new \PDO('sqlite:' . $this->dbPath);
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        return $pdo;
    }

    private function findRowByEmail(string $email): ?array
    {
        $stmt = $this->pdo()->prepare('SELECT * FROM users WHERE email = :email LIMIT 1');
        $stmt->execute([':email' => mb_strtolower(trim($email))]);
        $row = $stmt->fetch(\PDO::FETCH_ASSOC);
        return is_array($row) ? $row : null;
    }

    public function loadUserByIdentifier(string $identifier): UserInterface
    {
        $row = $this->findRowByEmail($identifier);
        if ($row === null) {
            throw new UserNotFoundException(sprintf('Utilisateur "%s" introuvable.', $identifier));
        }
        return User::fromDatabaseRow($row);
    }

    public function refreshUser(UserInterface $user): UserInterface
    {
        if (!$this->supportsClass($user::class)) {
            throw new UserNotFoundException('Classe non supportée.');
        }
        $row = $this->findRowByEmail($user->getUserIdentifier());
        if ($row === null) {
            throw new UserNotFoundException(sprintf('Utilisateur "%s" introuvable.', $user->getUserIdentifier()));
        }
        return User::fromDatabaseRow($row);
    }

    public function supportsClass(string $class): bool
    {
        return $class === User::class || is_subclass_of($class, User::class);
    }
}
