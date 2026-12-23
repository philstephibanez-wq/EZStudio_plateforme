<?php

declare(strict_types=1);

namespace Shared\Controller;

use PDO;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Catalogue public EZScore de la plateforme (front ezscore, charte graphique plateforme).
 * Liste les chansons de la BDD ezscore (data/databases/ezstudio_dev.sqlite en dev).
 */
final class CatalogController extends AbstractController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    #[Route('/catalogue', name: 'app_catalog', methods: ['GET'])]
    public function index(): Response
    {
        // Anonyme → accueil (le catalogue y est présenté en lecture seule).
        if ($this->getUser() === null) {
            return new \Symfony\Component\HttpFoundation\RedirectResponse($this->generateUrl('app_landing'));
        }
        $dbFile = $this->projectDir . '/data/databases/ezstudio_dev.sqlite';
        if (!is_file($dbFile)) {
            $dbFile = $this->projectDir . '/data/databases/ezstudio.sqlite';
        }
        $songs = [];
        if (is_file($dbFile)) {
            $db = new PDO('sqlite:' . $dbFile);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            $songs = $db->query(
                "SELECT s.id, s.title, s.artist, s.author, s.composer, s.status, s.cover_path, s.published_at,
                        COALESCE(AVG(r.rating), 0) AS avg_rating, COUNT(r.id) AS ratings_count
                 FROM songs s LEFT JOIN song_ratings r ON r.song_id = s.id
                 GROUP BY s.id ORDER BY s.title COLLATE NOCASE"
            )->fetchAll(PDO::FETCH_ASSOC);
        }

        $versionFile = $this->projectDir . '/VERSION';
        return $this->render('@shared/catalog/index.html.twig', [
            'songs' => $songs,
            'is_authenticated' => $this->getUser() !== null,
            'platform_version' => is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '',
        ]);
    }
}
