<?php

namespace EZSLab\Controller;

use EZSLab\Service\Database;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\File\UploadedFile;
use Symfony\Component\HttpFoundation\RedirectResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

/**
 * Import en 2 étapes :
 *  1. POST /import/step1 : audio + titre/artiste (pré-remplis depuis le nom de fichier),
 *     le fichier est mis en staging (var/tmp/import/<token>.<ext>) avec un token de session.
 *  2. POST /import/source : pochette optionnelle (avec aperçu étape 2), puis validation :
 *     sha256, empreinte Acoustid (fpcalc, local), pochette, createSong, bascule sur le PROFILE.
 */
final class SourceImportController extends AbstractController
{
    private const ALLOWED_AUDIO = ['mp3', 'wav', 'flac', 'ogg', 'oga', 'm4a', 'mp4', 'aac'];

    private function stagingDir(): string
    {
        $dir = $this->getParameter('kernel.project_dir') . '/var/tmp/import';
        if (!is_dir($dir)) {
            mkdir($dir, 0777, true);
        }
        return $dir;
    }

    #[Route('/import/step1', name: 'workbench_import_step1', methods: ['POST'])]
    public function step1(Request $request): Response
    {
        /** @var UploadedFile|null $audio */
        $audio = $request->files->get('audio');
        if (!$audio instanceof UploadedFile || !$audio->isValid()) {
            return new Response('Fichier audio invalide.', 400);
        }
        $original = $audio->getClientOriginalName();
        $ext = strtolower(pathinfo($original, PATHINFO_EXTENSION));
        if (!in_array($ext, self::ALLOWED_AUDIO, true)) {
            return new Response('Format audio non supporté.', 415);
        }
        $title = trim((string) $request->request->get('title', '')) ?: pathinfo($original, PATHINFO_FILENAME);
        $artist = trim((string) $request->request->get('artist', ''));

        $token = bin2hex(random_bytes(16));
        $staged = $this->stagingDir() . '/' . $token . '.' . $ext;
        $audio->move($this->stagingDir(), $token . '.' . $ext);

        $session = $request->getSession();
        $session->set('import_staging', [
            'token' => $token,
            'ext' => $ext,
            'original' => $original,
            'title' => $title,
            'artist' => $artist,
            'staged' => $staged,
        ]);

        return $this->render('profile/import.html.twig', [
            'step' => 2,
            'staged' => ['original' => $original, 'title' => $title, 'artist' => $artist, 'token' => $token],
        ]);
    }

    #[Route('/import/source', name: 'workbench_import_source', methods: ['POST'])]
    public function import(Request $request, Database $db, \EZSLab\Service\AudioSourceResolver $audioSources, \EZSLab\Service\AudioFingerprintService $fingerprints, \EZSLab\Service\CoverService $covers): Response
    {
        $session = $request->getSession();
        $staging = $session->get('import_staging');
        if (!is_array($staging) || !is_file((string) ($staging['staged'] ?? ''))) {
            return new RedirectResponse($this->generateUrl('workbench_import'));
        }
        $token = (string) $staging['token'];
        $ext = (string) $staging['ext'];
        $original = (string) $staging['original'];
        $title = (string) $staging['title'];
        $artist = (string) $staging['artist'];
        $stagedPath = (string) $staging['staged'];

        /** @var UploadedFile|null $cover */
        $cover = $request->files->get('cover');

        $sha = hash_file('sha256', $stagedPath);
        if (!is_string($sha) || $sha === '') {
            return new Response('Impossible de calculer SHA-256.', 500);
        }

        $projectDir = (string) $this->getParameter('kernel.project_dir');
        $targetDir = $audioSources->root();
        if (!is_dir($targetDir) && !mkdir($targetDir, 0777, true) && !is_dir($targetDir)) {
            return new Response('Impossible de créer le stockage IMPORT.', 500);
        }

        $targetPath = $targetDir . DIRECTORY_SEPARATOR . $sha . '.' . $ext;
        if (is_file($targetPath) && hash_file('sha256', $targetPath) !== $sha) {
            throw new \RuntimeException('existing_audio_sha256_mismatch');
        }
        if (!is_file($targetPath)) {
            rename($stagedPath, $targetPath);
        } else {
            @unlink($stagedPath);
        }
        $session->remove('import_staging');

        // Empreinte Acoustid calculée EN LOCAL (fpcalc) à la validation finale.
        $fingerprint = $fingerprints->fingerprint($targetPath);
        $songId = $db->createSong($title, $artist, $original, $sha, $fingerprint);
        // audio_sha256 is the sole persisted media identity (UID interne).

        if ($cover instanceof UploadedFile && $cover->isValid()) {
            try {
                $covers->storeUpload($sha, $cover->getPathname(), (string) $cover->getClientOriginalName());
            } catch (\InvalidArgumentException $e) {
                return new Response('Pochette refusée : ' . $e->getMessage(), 422);
            }
        }

        // Contrat : après validation, on bascule directement sur le PROFILE de la chanson.
        return new RedirectResponse($this->generateUrl('workbench_profile', ['song' => $songId]));
    }
}
