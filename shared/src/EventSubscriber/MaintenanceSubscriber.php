<?php

declare(strict_types=1);

namespace Shared\EventSubscriber;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\RequestEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Twig\Environment;

/**
 * Mode maintenance : si var/maintenance.{dev|prod}.on existe selon l'hôte
 * (127.0.0.1/localhost/*.local = dev, domaine public = prod), toute requête
 * reçoit la page de maintenance en 503. /health reste servi pour le monitoring.
 * Priorité 1024 : avant sécurité et routage métier.
 */
#[AsEventListener(event: KernelEvents::REQUEST, priority: 1024)]
final class MaintenanceSubscriber
{
    public function __construct(
        private readonly Environment $twig,
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    public function onKernelRequest(RequestEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $host = strtolower($event->getRequest()->getHost());
        $isLocal = in_array($host, ['127.0.0.1', 'localhost'], true) || str_ends_with($host, '.local');
        $flag = $this->projectDir . '/var/maintenance.' . ($isLocal ? 'dev' : 'prod') . '.on';

        if (!is_file($flag)) {
            return;
        }
        if (str_starts_with($event->getRequest()->getPathInfo(), '/health')) {
            return;
        }
        $html = $this->twig->render('@shared/maintenance/index.html.twig');
        $response = new Response($html, Response::HTTP_SERVICE_UNAVAILABLE);
        $response->headers->set('Retry-After', '120');
        $response->headers->set('Cache-Control', 'noindex, no-store');
        $event->setResponse($response);
    }
}
