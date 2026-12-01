<?php
declare(strict_types=1);

namespace Shared\IO;

/** Lecture JSON tolérante d'un fichier : tableau en cas de succès, [] sinon. */
final class JsonFile
{
    public static function readArray(string $path): array
    {
        if ($path === '' || !is_file($path)) {
            return [];
        }
        $raw = file_get_contents($path);
        if ($raw === false) {
            return [];
        }
        $data = json_decode($raw, true);

        return is_array($data) ? $data : [];
    }
}
