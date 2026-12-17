<?php

declare(strict_types=1);

namespace EZSLab\Controller;

use EZSLab\Service\CoverService;
use EZSLab\Service\Database;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\BinaryFileResponse;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Sert les pochettes (covers) des chansons, ancrées sur le hash audio, depuis
 * data/uploads/covers (même URL que le legacy /uploads/covers/...).
 * Une frontière de confiance = un contrôleur : lecture seule, hash validé.
 */
final class CoverController extends AbstractController
{
    #[Route('/uploads/covers/{hash}.{ext}', name: 'lab_cover', methods: ['GET'], requirements: ['hash' => '[0-9a-f]{64}', 'ext' => 'jpg|png|webp|avif'])]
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
        // Aucune mise en cache navigateur : une pochette modifiée/remplacée (même URL, hash audio)
        // doit être rechargée à chaque affichage. Le cache-buster ?v=<mtime> dans l'URL
        // force en plus tout cache intermédiaire.
        $response->headers->set('Cache-Control', 'no-store, must-revalidate');
        $response->headers->set('Pragma', 'no-cache');
        $response->headers->set('Expires', '0');

        return $response;
    }

    /**
     * Import manuel d'une pochette pour une chanson (formulaire titre/interprète de la page profile).
     * Réservé au LAB local (mêmes garde-fous que l'expertise) ; stockage ancré sur le hash audio.
     */
    #[Route('/profile/song/{id<\d+>}/cover', name: 'profile_song_cover_upload', methods: ['POST'])]
    public function upload(int $id, Request $request, Database $db, CoverService $covers): Response
    {
        if (!in_array($request->server->get('REMOTE_ADDR'), ['127.0.0.1', '::1'], true)
            || ($request->headers->get('Origin') !== null && $request->headers->get('Origin') !== $request->getSchemeAndHttpHost())
            || $request->headers->get('X-EZS-Cover') !== 'upload') {
            return new JsonResponse(['error' => 'Upload réservé au LAB local.'], 403);
        }
        $song = $db->pdo()->prepare('SELECT audio_sha256 FROM songs WHERE id=?');
        $song->execute([$id]);
        $hash = (string) ($song->fetchColumn() ?: '');
        if (CoverService::sanitizeHash($hash) === null) {
            return new JsonResponse(['error' => 'Chanson introuvable.'], 404);
        }
        try {
            $file = $request->files->get('cover');
            if ($file === null || !$file->isValid()) {
                return new JsonResponse(['error' => 'Aucun fichier image reçu.'], 422);
            }
            $ext = $covers->storeUpload($hash, $file->getPathname(), $file->getClientOriginalName());
        } catch (\InvalidArgumentException $e) {
            return new JsonResponse(['error' => $e->getMessage()], 422);
        } catch (\Throwable $e) {
            return new JsonResponse(['error' => 'Upload impossible : ' . $e->getMessage()], 422);
        }

        return new JsonResponse(['ok' => true, 'song_id' => $id, 'ext' => $ext]);
    }
}
