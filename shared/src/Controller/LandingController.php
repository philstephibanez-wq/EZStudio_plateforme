<?php

declare(strict_types=1);

namespace Shared\Controller;

use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Page d'accueil publique de la plateforme (front dev local / futur front public).
 * Si maintenance : le MaintenanceSubscriber renvoie déjà la 503 avant ce contrôleur.
 */
final class LandingController extends AbstractController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    #[Route('/', name: 'app_landing', methods: ['GET'])]
    public function index(): Response
    {
        // Connecté = plus jamais la landing : admin → orchestrator, autres → catalogue ezscore.
        if ($this->getUser() !== null) {
            $target = $this->isGranted('ROLE_ADMIN') ? 'ezs_v2_infrastructure_page' : 'app_catalog';
            return new \Symfony\Component\HttpFoundation\RedirectResponse($this->generateUrl($target));
        }

        $version = is_file($this->projectDir . '/VERSION') ? trim((string) file_get_contents($this->projectDir . '/VERSION')) : '';

        return $this->render('@shared/landing/index.html.twig', [
            'is_authenticated' => false,
            'platform_version' => $version,
        ]);
    }
}
