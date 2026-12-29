<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Internal;

use InvalidArgumentException;
use RuntimeException;

/**
 * The only place in the package that executes a PHP file chosen at runtime.
 *
 * Accepts a readable regular local file with the .php extension. Stream wrappers and NUL bytes
 * are rejected, and the file is executed by its resolved absolute path. The contents remain
 * trusted: the application decides which manifest and which source directories to pass.
 *
 * @internal
 */
final class TrustedFile
{
    /**
     * Whether $path names a local .php file, regardless of whether that file exists.
     */
    public static function isSupportedPath(string $path): bool
    {
        return self::isLocal(path: $path) && preg_match('~\.php\\z~i', $path) === 1;
    }

    /**
     * Rejects a manifest path that resolve() could never accept.
     */
    public static function assertPath(string $path): void
    {
        if (!self::isSupportedPath(path: $path)) {
            throw new InvalidArgumentException(message: sprintf(
                'The events manifest must be a local .php file, got %s.',
                str_replace("\0", '\\0', $path),
            ));
        }
    }

    public static function resolve(string $path): string
    {
        if (!self::isLocal(path: $path)) {
            throw new RuntimeException(message: 'Only a local PHP file path can be loaded.');
        }

        $file = realpath($path);
        if ($file === false || !is_file($file) || !is_readable($file) || strtolower(pathinfo($file, PATHINFO_EXTENSION)) !== 'php') {
            throw new RuntimeException(message: sprintf('%s is not a readable local .php file.', $path));
        }

        return $file;
    }

    public static function load(string $path): mixed
    {
        $file = self::resolve(path: $path);

        return require $file;
    }

    private static function isLocal(string $path): bool
    {
        return $path !== '' && !str_contains($path, "\0") && preg_match('~\\A[a-zA-Z][a-zA-Z0-9+.-]+:~', $path) !== 1;
    }
}
