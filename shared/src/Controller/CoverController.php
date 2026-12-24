<?php

declare(strict_types=1);

namespace Shared\Controller;

use Symfony\Component\DependencyInjection\Attribute\Autowire;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sert les pochettes depuis data/uploads/covers/<hash>.<ext> — même URL et même
 * convention que le lab (/uploads/covers/...).
 */
final class CoverController
{
    public function __construct(
        #[Autowire('%kernel.project_dir%')] private readonly string $projectDir,
    ) {
    }

    #[Route('/uploads/covers/{hash}.{ext}', name: 'shared_cover', methods: ['GET'], requirements: ['hash' => '[0-9a-f]{64}', 'ext' => 'jpg|png|webp|avif'])]
    public function cover(string $hash, string $ext): Response
    {
        $path = $this->projectDir . '/data/uploads/covers/' . strtolower($hash) . '.' . strtolower($ext);
        if (!is_file($path) || filesize($path) === 0) {
            return new Response('', 404);
        }
        $mime = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'avif' => 'image/avif'][$ext] ?? 'application/octet-stream';
        return new BinaryFileResponse($path, 200, ['Content-Type' => $mime, 'Cache-Control' => 'public, max-age=86400']);
    }
}
