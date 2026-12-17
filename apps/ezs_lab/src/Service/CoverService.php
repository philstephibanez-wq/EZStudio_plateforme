<?php

declare(strict_types=1);

namespace EZSLab\Service;

/**
 * Pochettes (covers) des chansons, ancrées sur le hash audio (UID).
 *
 * Source : pochette embarquée dans le MP3 d'import (stream vidéo APIC), extraite
 * vers data/uploads/covers/<audio_sha256>.<ext> à la première demande (cache).
 * Aucun upload manuel ici : la donnée vient du fichier audio lui-même.
 * Lecture seule vis-à-vis de la FIFO et des jobs en cours.
 */
final class CoverService
{
    private const ALLOWED_EXT = ['jpg' => 'image/jpeg', 'png' => 'image/png', 'webp' => 'image/webp', 'avif' => 'image/avif'];

    public function __construct(
        private readonly string $platformRoot,
    ) {
    }

    private function coversDir(): string
    {
        // Toutes les données (mp3, covers, stems…) vivent sous data/.
        return $this->platformRoot . '/data/uploads/covers';
    }

    private function importDir(): string
    {
        // Même racine configurable que AudioSourceResolver (EZSTUDIO_IMPORTS_ROOT),
        // par défaut data/uploads/mp3 (données sous data/).
        $configured = trim((string) ($_ENV['EZSTUDIO_IMPORTS_ROOT'] ?? $_SERVER['EZSTUDIO_IMPORTS_ROOT'] ?? getenv('EZSTUDIO_IMPORTS_ROOT') ?: ''));

        return $configured !== '' ? $configured : $this->platformRoot . '/data/uploads/mp3';
    }

    /** Hash valide (UID audio) ou null. */
    public static function sanitizeHash(string $hash): ?string
    {
        return preg_match('/\A[0-9a-f]{64}\z/i', $hash) ? strtolower($hash) : null;
    }

    /** Chemin absolu de la cover en cache si déjà extraite, sinon null. */
    public function cachedPath(string $audioHash): ?string
    {
        $hash = self::sanitizeHash($audioHash);
        if ($hash === null) {
            return null;
        }
        foreach (array_keys(self::ALLOWED_EXT) as $ext) {
            $p = $this->coversDir() . '/' . $hash . '.' . $ext;
            if (is_file($p) && filesize($p) > 0) {
                return $p;
            }
        }

        return null;
    }

    /** Extrait la pochette embarquée du MP3 vers le cache. Retourne le chemin ou null. */
    public function extractFromAudio(string $audioHash): ?string
    {
        $hash = self::sanitizeHash($audioHash);
        if ($hash === null) {
            return null;
        }
        $cached = $this->cachedPath($hash);
        if ($cached !== null) {
            return $cached;
        }
        $mp3 = $this->importDir() . '/' . $hash . '.mp3';
        if (!is_file($mp3)) {
            return null;
        }
        // Sonde le codec de l'image embarquée pour choisir l'extension.
        $codec = $this->probeVideoCodec($mp3);
        $ext = match ($codec) {
            'png' => 'png',
            'webp' => 'webp',
            'avif', 'av1' => 'avif',
            default => 'jpg',
        };
        $dir = $this->coversDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            return null;
        }
        $tmp = $dir . '/.' . $hash . '.' . $ext . '.' . getmypid() . '.tmp';
        $out = $dir . '/' . $hash . '.' . $ext;
        $cmd = sprintf(
            'ffmpeg -v error -y -i %s -an -map 0:v:0 -c:v copy -f image2 %s',
            escapeshellarg($mp3),
            escapeshellarg($tmp)
        );
        exec($cmd, $o, $code);
        if ($code !== 0 || !is_file($tmp) || filesize($tmp) === 0) {
            @unlink($tmp);

            return null;
        }
        if (!@rename($tmp, $out)) {
            @unlink($tmp);

            return null;
        }

        return $out;
    }

    /** Vrai si une cover existe déjà en cache (sans extraction). */
    public function hasCached(string $audioHash): bool
    {
        return $this->cachedPath($audioHash) !== null;
    }

    /** Vrai si une cover est disponible (en cache OU embarquée dans le MP3). */
    public function hasCover(string $audioHash): bool
    {
        $hash = self::sanitizeHash($audioHash);
        if ($hash === null) {
            return false;
        }
        if ($this->hasCached($hash)) {
            return true;
        }
        $mp3 = $this->importDir() . '/' . $hash . '.mp3';

        return is_file($mp3) && $this->probeVideoCodec($mp3) !== null;
    }

    /** Chemin de la cover, avec extraction si embarquée. */
    public function coverPath(string $audioHash): ?string
    {
        return $this->cachedPath($audioHash) ?? $this->extractFromAudio($audioHash);
    }

    /**
     * Infos cover pour l'URL : extension + version (mtime du fichier en cache).
     * Le ?v= force le navigateur à recharger quand le fichier change sur disque.
     *
     * @return array{ext: string, v: int}|null
     */
    public function coverInfo(string $audioHash): ?array
    {
        $cached = $this->cachedPath($audioHash);
        if ($cached !== null) {
            return ['ext' => strtolower(pathinfo($cached, PATHINFO_EXTENSION)), 'v' => (int) @filemtime($cached)];
        }
        $ext = $this->coverExt($audioHash);
        if ($ext === null) {
            return null;
        }

        return ['ext' => $ext, 'v' => 0];
    }

    /** Extension de la cover disponible (cache ou embarquée), ou null. */
    public function coverExt(string $audioHash): ?string
    {
        $cached = $this->cachedPath($audioHash);
        if ($cached !== null) {
            return strtolower(pathinfo($cached, PATHINFO_EXTENSION));
        }
        $hash = self::sanitizeHash($audioHash);
        $mp3 = $hash === null ? null : $this->importDir() . '/' . $hash . '.mp3';
        if ($mp3 === null || !is_file($mp3)) {
            return null;
        }

        return match ($this->probeVideoCodec($mp3)) {
            'png' => 'png',
            'webp' => 'webp',
            'avif', 'av1' => 'avif',
            'mjpeg', 'jpeg', 'bmp', 'gif' => 'jpg',
            default => null,
        };
    }

    /** Content-Type pour une cover, ou null. */
    public function mimeFor(string $path): ?string
    {
        $ext = strtolower(pathinfo($path, PATHINFO_EXTENSION));

        return self::ALLOWED_EXT[$ext] ?? null;
    }

    public const MAX_UPLOAD_BYTES = 2097152; // 2 Mo

    /**
     * Enregistre une pochette uploadée manuellement pour un hash audio.
     * Validation stricte : extension + magic bytes (finfo), taille max 2 Mo.
     * Le nom de fichier final est dérivé du hash audio (jamais du nom uploadé).
     *
     * @return string extension retenue ('jpg'|'png'|'webp'|'avif')
     */
    public function storeUpload(string $audioHash, string $tmpPath, string $originalName): string
    {
        $hash = self::sanitizeHash($audioHash);
        if ($hash === null || !is_file($tmpPath) || filesize($tmpPath) === 0) {
            throw new \InvalidArgumentException('cover_upload_invalid');
        }
        if (filesize($tmpPath) > self::MAX_UPLOAD_BYTES) {
            throw new \InvalidArgumentException('cover_trop_volumineuse (max 2 Mo)');
        }
        $ext = strtolower(pathinfo($originalName, PATHINFO_EXTENSION));
        if (!isset(self::ALLOWED_EXT[$ext])) {
            throw new \InvalidArgumentException('cover_extension_refusee (jpg, png, webp, avif)');
        }
        $finfo = new \finfo(FILEINFO_MIME_TYPE);
        $mime = (string) $finfo->file($tmpPath);
        if ($mime !== self::ALLOWED_EXT[$ext]) {
            throw new \InvalidArgumentException('cover_mime_incoherent');
        }
        // TOUTE image uploadée est convertie en PNG : le catalogue et la route
        // lab_cover servent ainsi un format universel (jpg/png/webp/avif acceptés
        // en entrée, toujours stockés en .png).
        $pngTmp = $tmpPath . '.pngconv';
        $cmd = sprintf('ffmpeg -v error -y -i %s -frames:v 1 -c:v png -f image2 %s', escapeshellarg($tmpPath), escapeshellarg($pngTmp));
        exec($cmd, $o, $code);
        if ($code !== 0 || !is_file($pngTmp) || filesize($pngTmp) === 0) {
            @unlink($pngTmp);
            throw new \RuntimeException('cover_conversion_png_impossible');
        }
        if (!@rename($pngTmp, $tmpPath)) {
            @unlink($pngTmp);
            throw new \RuntimeException('cover_conversion_png_impossible');
        }
        $ext = 'png';
        $dir = $this->coversDir();
        if (!is_dir($dir) && !@mkdir($dir, 0775, true) && !is_dir($dir)) {
            throw new \RuntimeException('cover_dir_indisponible');
        }
        // Supprime une éventuelle cover d'une autre extension pour ce hash.
        foreach (array_keys(self::ALLOWED_EXT) as $old) {
            if ($old !== $ext) {
                @unlink($dir . '/' . $hash . '.' . $old);
            }
        }
        $target = $dir . '/' . $hash . '.' . $ext;
        $tmp = $dir . '/.' . $hash . '.' . $ext . '.' . getmypid() . '.tmp';
        if (!@rename($tmpPath, $tmp) && !@copy($tmpPath, $tmp)) {
            throw new \RuntimeException('cover_deplacement_impossible');
        }
        if (!@rename($tmp, $target)) {
            @unlink($tmp);
            throw new \RuntimeException('cover_ecriture_impossible');
        }

        return $ext;
    }

    private function probeVideoCodec(string $mp3): ?string
    {
        $cmd = sprintf(
            'ffprobe -v error -select_streams v:0 -show_entries stream=codec_name -of csv=p=0 %s',
            escapeshellarg($mp3)
        );
        $out = [];
        exec($cmd, $out, $code);
        $codec = strtolower(trim((string) ($out[0] ?? '')));

        return $code === 0 && $codec !== '' ? $codec : null;
    }
}
