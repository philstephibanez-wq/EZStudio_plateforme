<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? $context['HTTP_HOST'] ?? ''));
    $hostOnly = strtok($host, ':');

    // Domaine public courant (EZS_PUBLIC_DOMAIN) : lab.<domaine> sert le noyau ezs_lab,
    // l'apex et le reste servent l'orchestrator. Changer d'adresse = 1 env, pas de code.
    $publicDomain = strtolower((string) ($_ENV['EZS_PUBLIC_DOMAIN'] ?? $_SERVER['EZS_PUBLIC_DOMAIN'] ?? getenv('EZS_PUBLIC_DOMAIN') ?: 'ezstudio.local'));

    $appId = match ($hostOnly) {
        'lab.' . $publicDomain        => 'ezs_lab',
        'lab.ezstudio.local'          => 'ezs_lab',
        'orchestrator.' . $publicDomain => 'orchestrator',
        'orchestrator.ezstudio.local' => 'orchestrator',
        'dev.' . $publicDomain        => 'orchestrator',
        'dev.ezstudio.local'          => 'orchestrator',
        $publicDomain                 => 'orchestrator',
        'ezstudio.local'              => 'orchestrator',
        // Front public en attendant : noyau orchestrator (le 503 maintenance est servi par
        // MaintenanceSubscriber). Remettre 'ezscore' quand le front ezscore de la plateforme existe.
        'ezscore.logandplay.com'      => 'orchestrator',
        'dev.logandplay.com'          => 'orchestrator',
        // Front DEV local : landing plateforme (orchestrator sert la landing en '/', /jobs pour l'admin)
        '127.0.0.1'                   => 'orchestrator',
        'localhost'                   => 'orchestrator',
        default                       => $context['APP_ID'] ?? 'orchestrator',
    };

    $_SERVER['APP_ID'] = $appId;
    $_ENV['APP_ID'] = $appId;

    return new Kernel($context['APP_ENV'], (bool) $context['APP_DEBUG'], $appId);
};
