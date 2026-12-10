<?php

declare(strict_types=1);

namespace EZStudioDev\Controller;

use EZStudioDev\Service\DocumentaryExpertiseService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final class DocumentaryExpertiseController extends AbstractController
{
    #[Route('/expertise/documentaire', name: 'ezscore_dev_documentary_expertise', methods: ['GET', 'POST'])]
    public function index(Request $request, DocumentaryExpertiseService $expertise): Response
    {
        $title = trim($request->request->getString('titre', $request->query->getString('titre')));
        $artist = trim($request->request->getString('interprete', $request->query->getString('interprete')));
        $duration = trim($request->request->getString('duree', $request->query->getString('duree')));
        $result = null;
        $error = null;

        if ($request->isMethod('POST')) {
            if (!$this->isCsrfTokenValid('documentary_expertise', $request->request->getString('_token'))) {
                throw $this->createAccessDeniedException('Jeton CSRF invalide.');
            }
            if ($title === '' || $artist === '' || mb_strlen($title) > 200 || mb_strlen($artist) > 200 || mb_strlen($duration) > 20) {
                $error = 'Titre et interprète sont obligatoires (200 caractères maximum). Durée : 20 caractères maximum.';
            } else {
                try {
                    $result = $expertise->document($title, $artist, $duration);
                } catch (\Throwable $exception) {
                    $error = $exception->getMessage();
                }
            }
        }

        $jsonl = $result === null ? null : json_encode($result, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR);

        return $this->render('documentary_expertise/index.html.twig', [
            'titre' => $title,
            'interprete' => $artist,
            'duree' => $duration,
            'result' => $result,
            'jsonl' => $jsonl,
            'error' => $error,
            'csrf_token' => $this->container->get('security.csrf.token_manager')->getToken('documentary_expertise')->getValue(),
        ]);
    }
}
