<?php

declare(strict_types=1);

namespace Shared\Security;

/**
 * Hôtes internes autorisés (loopback + orchestrator du domaine public courant).
 * Dérivés de EZS_PUBLIC_DOMAIN : changer d'adresse de la plateforme ne change
 * qu'une variable d'env, pas le code.
 */
final class InternalHosts
{
    /** @return list<string> */
    public static function list(): array
    {
        $domain = strtolower((string) ($_ENV['EZS_PUBLIC_DOMAIN'] ?? $_SERVER['EZS_PUBLIC_DOMAIN'] ?? 'ezstudio.local'));
        $extra = (string) ($_ENV['EZS_INTERNAL_HOSTS_EXTRA'] ?? $_SERVER['EZS_INTERNAL_HOSTS_EXTRA'] ?? '');

        // L'apex du domaine public est aussi un hôte interne : les appels
        // serveur -> serveur (ex. lab -> orchestrator /api/v2/queue/snapshot)
        // passent par l'apex avec Host: <domaine>.
        $hosts = ['127.0.0.1', 'localhost', $domain, 'orchestrator.' . $domain];
        foreach (array_filter(array_map('trim', explode(',', $extra))) as $h) {
            $hosts[] = strtolower($h);
        }

        return array_values(array_unique($hosts));
    }

    public static function isInternal(string $host): bool
    {
        return in_array(strtolower($host), self::list(), true);
    }
}
