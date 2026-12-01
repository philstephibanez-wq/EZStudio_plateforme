<?php
declare(strict_types=1);
namespace Shared\Runtime;

/** Resolve a real PHP CLI executable, never the web-server binary. */
final class PhpCli
{
    public static function resolve(): string
    {
        $configured = getenv('EZS_PHP_CLI');
        if (is_string($configured) && $configured !== '') {
            return self::validate($configured);
        }
        if (PHP_SAPI === 'cli' && self::valid(PHP_BINARY)) {
            return self::validate(PHP_BINARY);
        }
        $name = PHP_OS_FAMILY === 'Windows' ? 'php.exe' : 'php';
        // Fallback: the directory of the current binary (e.g. FrankenPHP ships a
        // working php.exe next to the server binary); the basename check in
        // valid() guarantees we never pick the web-server binary itself.
        $candidates = explode(PATH_SEPARATOR, (string) getenv('PATH'));
        $candidates[] = dirname(PHP_BINARY);
        foreach ($candidates as $directory) {
            $directory = trim($directory, '"');
            if ($directory === '' || !self::absolute($directory)) continue;
            $candidate = rtrim($directory, '/\\') . DIRECTORY_SEPARATOR . $name;
            if (self::valid($candidate)) return self::validate($candidate);
        }
        throw new \RuntimeException('EZS_PHP_CLI_NOT_FOUND');
    }
    private static function absolute(string $path): bool
    {
        return PHP_OS_FAMILY === 'Windows'
            ? (bool) preg_match('~^[A-Za-z]:[/\\\\]~D', $path)
            : str_starts_with($path, '/');
    }
    private static function valid(string $path): bool
    {
        return self::absolute($path) && in_array(strtolower(basename($path)), ['php', 'php.exe'], true)
            && is_file($path) && is_executable($path);
    }
    private static function validate(string $path): string
    {
        if (!self::valid($path)) throw new \RuntimeException('EZS_PHP_CLI_INVALID');
        $real = realpath($path);
        if ($real === false) throw new \RuntimeException('EZS_PHP_CLI_INVALID');
        return $real;
    }
}
