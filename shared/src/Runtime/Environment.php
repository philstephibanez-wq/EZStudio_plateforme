<?php
declare(strict_types=1);

namespace Shared\Runtime;

/** Environnement d'exécution partagé (détection du contexte de test). */
final class Environment
{
    public static function isTest(): bool
    {
        return ($_SERVER['APP_ENV'] ?? $_ENV['APP_ENV'] ?? getenv('APP_ENV')) === 'test';
    }

    public static function appEnv(): string
    {
        return (string) ($_SERVER['APP_ENV'] ?? getenv('APP_ENV') ?: '');
    }
}
