<?php
declare(strict_types=1);
namespace Shared\Database;

/** R7C partial: block known foreign databases before PDO opens them. */
final class SqlitePathGuard
{
    public static function assertRole(string $path, string $role, string $root): void
    {
        $roles = [
            'lab' => ['data/databases/EZS_Lab.sqlite', 'var/benchmark_test.sqlite'],
            'orchestrator' => ['data/databases/EZS_Orchestrator.sqlite', 'var/orchestrator_test.sqlite'],
            'ezscore' => ['data/ezstudio.sqlite', 'var/ezstudio_test.sqlite'],
            'ezscore_dev' => ['data/ezstudio_dev.sqlite', 'var/ezstudio_dev_test.sqlite'],
        ];
        if (!isset($roles[$role]) || $path === '' || str_contains($path, "\0") || preg_match('/^file:/i', $path)) {
            throw new \InvalidArgumentException('EZS_DB_PATH_INVALID');
        }
        if ($path === ':memory:') { return; }
        $actual = self::canonical($path);
        foreach ($roles as $owner => $paths) {
            if ($owner === $role) { continue; }
            foreach ($paths as $relative) {
                $foreign = $root . '/' . $relative;
                $a = @stat($path); $b = @stat($foreign);
                $sameInode = $a !== false && $b !== false && $a['ino'] !== 0 && $a['ino'] === $b['ino'] && $a['dev'] === $b['dev'];
                if ($actual === self::canonical($foreign) || $sameInode) {
                    throw new \RuntimeException('EZS_DB_CROSS_SITE_DENIED');
                }
            }
        }
    }

    private static function canonical(string $path): string
    {
        $resolved = realpath($path);
        if ($resolved === false) {
            $parent = dirname($path);
            $resolved = $parent === $path ? $path : self::canonical($parent) . '/' . basename($path);
        }
        $resolved = str_replace('\\', '/', $resolved);
        return PHP_OS_FAMILY === 'Windows' ? strtolower($resolved) : $resolved;
    }
}
