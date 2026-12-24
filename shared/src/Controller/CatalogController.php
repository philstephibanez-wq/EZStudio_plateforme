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
        // Ezscore plateforme lit la BDD du lab (plateforme) : c'est elle qui a les chansons + pochettes.
        $dbFile = $this->projectDir . '/data/databases/EZS_Lab.sqlite';
        if (!is_file($dbFile)) {
            $dbFile = $this->projectDir . '/data/databases/ezstudio_dev.sqlite';
        }
        $songs = [];
        $coversDir = $this->projectDir . '/data/uploads/covers';
        if (is_file($dbFile)) {
            $db = new PDO('sqlite:' . $dbFile);
            $db->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
            // Schéma lab : songs(id,title,artist,source_filename,audio_sha256,...).
            // Pochette = /uploads/covers/<audio_sha256>.<ext> (même convention que le lab).
            $rows = $db->query('SELECT id, title, artist, audio_sha256 FROM songs ORDER BY title COLLATE NOCASE')->fetchAll(PDO::FETCH_ASSOC);
            foreach ($rows as $r) {
                $cover = null;
                $hash = strtolower(trim((string) ($r['audio_sha256'] ?? '')));
                if (preg_match('/\A[0-9a-f]{64}\z/', $hash)) {
                    foreach (['jpg', 'png', 'webp', 'avif'] as $ext) {
                        if (is_file($coversDir . '/' . $hash . '.' . $ext)) { $cover = '/uploads/covers/' . $hash . '.' . $ext; break; }
                    }
                }
                $songs[] = [
                    'id' => $r['id'], 'title' => $r['title'], 'artist' => $r['artist'],
                    'author' => null, 'composer' => null, 'status' => 'imported',
                    'cover_path' => $cover, 'avg_rating' => 0, 'ratings_count' => 0,
                ];
            }
        }

        $versionFile = $this->projectDir . '/VERSION';
        return $this->render('@shared/catalog/index.html.twig', [
            'songs' => $songs,
            'is_authenticated' => $this->getUser() !== null,
            'platform_version' => is_file($versionFile) ? trim((string) file_get_contents($versionFile)) : '',
        ]);
    }
}
