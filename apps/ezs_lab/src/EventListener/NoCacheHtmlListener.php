<?php

declare(strict_types=1);

namespace EZSLab\EventListener;

use Symfony\Component\EventDispatcher\Attribute\AsEventListener;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Event\ResponseEvent;

/**
 * Aucune page HTML du LAB n'est mise en cache navigateur : la vérité servie à chaque
 * chargement, sans mirage du passé (les assets statiques gardent leur propre ?v=mtime).
 */
#[AsEventListener(event: 'kernel.response', method: 'onKernelResponse', priority: -100)]
final class NoCacheHtmlListener
{
    public function onKernelResponse(ResponseEvent $event): void
    {
        if (!$event->isMainRequest()) {
            return;
        }
        $response = $event->getResponse();
        $contentType = (string) $response->headers->get('Content-Type', '');
        if (!str_contains($contentType, 'text/html')) {
            return;
        }
        $response->headers->set('Cache-Control', 'no-store, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');
    }
}
