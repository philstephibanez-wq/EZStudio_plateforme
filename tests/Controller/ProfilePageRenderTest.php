<?php

declare(strict_types=1);

namespace App\Tests\Controller;

use App\Kernel;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

/**
 * Garde-fou anti-régression de l'affichage de la page profile (noyau lab, BDD dev en
 * lecture seule via le kernel) :
 * - le bloc "Pipeline des N moteurs" doit rendre ses lignes (la macro Twig doit etre
 *   importee dans le template inclus, pas seulement dans le parent) ;
 * - le run affiche par defaut doit etre le dernier run TERMINÉ, pas un run "queued"
 *   qui n'a encore rien produit (0 moteurs).
 */
final class ProfilePageRenderTest extends TestCase
{
    public function testProfilePageRendersHistoricalPipelineRows(): void
    {
        $_SERVER['APP_ID'] = $_ENV['APP_ID'] = 'ezs_lab';
        putenv('APP_ID=ezs_lab');
        $kernel = new Kernel('dev', false);
        $request = Request::create('http://lab.ezstudio.local/profile?song=10', 'GET');
        $response = $kernel->handle($request);
        $kernel->terminate($request, $response);

        $this->assertSame(200, $response->getStatusCode(), substr((string) $response->getContent(), 0, 300));
        $html = (string) $response->getContent();

        // Le bloc pipeline existe et son tableau contient l'en-tete + les lignes moteurs.
        $this->assertStringContainsString('id="profile-modules-details"', $html);
        $start = strpos($html, 'id="profile-modules-details"');
        $end = strpos($html, '</details>', $start);
        self::assertNotFalse($end, 'bloc details du pipeline introuvable');
        $block = substr($html, $start, $end - $start);
        $this->assertGreaterThanOrEqual(10, substr_count($block, '<tr'), 'lignes du pipeline non rendues (macro ezs_pipeline non importee dans le template inclus ?)');
        $this->assertGreaterThanOrEqual(6, substr_count($block, '<th'), 'en-tete du tableau pipeline non rendu');

        // Le run affiche par defaut est un run termine (pas un run queued a 0 moteurs).
        self::assertMatchesRegularExpression('/Pipeline des (\d+) moteurs · run #(\d+)/', $block, 'resume du pipeline absent');
        preg_match('/Pipeline des (\d+) moteurs · run #(\d+)/', $block, $m);
        $runId = (int) $m[2];
        $db = new \PDO('sqlite:' . dirname(__DIR__, 2) . '/data/databases/EZS_Lab.sqlite');
        $state = $db->query('SELECT state FROM scientific_runs WHERE id = ' . $runId)->fetchColumn();
        self::assertSame('done', $state, "le run affiche par defaut (#$runId) n'est pas termine (state=$state) : un run queued masque l'historique");
        $this->assertGreaterThanOrEqual(10, (int) $m[1], 'le pipeline historique devrait lister au moins 10 moteurs');
    }
}
