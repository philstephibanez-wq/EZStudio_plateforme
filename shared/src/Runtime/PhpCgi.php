<?php
declare(strict_types=1);
namespace Shared\Runtime;

/** Resolve a separate PHP CGI executable, never PHP CLI or FrankenPHP. */
final class PhpCgi
{
    public static function resolve(): string
    {
        $name = PHP_OS_FAMILY === 'Windows' ? 'php-cgi.exe' : 'php-cgi';
        $configured = getenv('EZS_PHP_CGI');
        $path = is_string($configured) && $configured !== ''
            ? $configured : dirname(PhpCli::resolve()).DIRECTORY_SEPARATOR.$name;
        $absolute = PHP_OS_FAMILY === 'Windows'
            ? (bool) preg_match('~^[A-Za-z]:[/\\\\]~D', $path)
            : str_starts_with($path, '/');
        if (!$absolute || strcasecmp(basename($path), $name) !== 0 || !is_file($path) || !is_executable($path)) {
            throw new \RuntimeException('EZS_PHP_CGI_INVALID');
        }
        $real = realpath($path);
        if ($real === false || strcasecmp(basename($real), $name) !== 0) {
            throw new \RuntimeException('EZS_PHP_CGI_INVALID');
        }
        return $real;
    }
}
