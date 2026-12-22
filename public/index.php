<?php

use App\Kernel;

require_once dirname(__DIR__).'/vendor/autoload_runtime.php';

return static function (array $context) {
    $host = strtolower((string) ($_SERVER['HTTP_HOST'] ?? $context['HTTP_HOST'] ?? ''));
    $hostOnly = strtok($host, ':');

    $appId = match ($hostOnly) {
        'lab.ezstudio.local'          => 'ezs_lab',
            'orchestrator.ezstudio.local' => 'orchestrator',
        'dev.ezstudio.local'          => 'orchestrator',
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
