<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\CoverService;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sert les pochettes (covers) des chansons, ancrées sur le hash audio, depuis
 * data/uploads/covers (même URL que le legacy /uploads/covers/...).
 * Une frontière de confiance = un contrôleur : lecture seule, hash validé.
 */
final class CoverController extends AbstractController
{
    #[Route('/uploads/covers/{hash}.{ext}', name: 'lab_cover', methods: ['GET'], requirements: ['hash' => '[0-9a-f]{64}', 'ext' => 'jpg|png|webp'])]
    public function cover(string $hash, string $ext, CoverService $covers): Response
    {
        $path = $covers->coverPath($hash);
        if ($path === null || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== strtolower($ext)) {
            return new Response('Pochette indisponible.', 404);
        }
        $mime = $covers->mimeFor($path);
        if ($mime === null) {
            return new Response('Pochette indisponible.', 404);
        }
        $response = new BinaryFileResponse($path);
        $response->headers->set('Content-Type', $mime);
        $response->headers->set('Cache-Control', 'public, max-age=86400');

        return $response;
    }
}
