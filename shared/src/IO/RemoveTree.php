<?php
declare(strict_types=1);

namespace Shared\IO;

/** Suppression récursive silencieuse d'un arbre de fichiers (best effort). */
final class RemoveTree
{
    public static function delete(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }

        $items = scandir($path);
        if ($items === false) {
            return;
        }

        foreach ($items as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $child = $path.DIRECTORY_SEPARATOR.$item;
            if (is_dir($child)) {
                self::delete($child);
            } else {
                @unlink($child);
            }
        }
        @rmdir($path);
    }
}
