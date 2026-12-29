<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures;

final class TempDir
{
    public static function create(string $prefix): string
    {
        $dir = sys_get_temp_dir() . '/bitrix-events-' . $prefix . '-' . bin2hex(random_bytes(6));
        mkdir($dir, 0o755, true);

        return (string) realpath($dir);
    }

    public static function remove(string $dir): void
    {
        if (!is_dir($dir)) {
            return;
        }
        foreach (scandir($dir) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $path = $dir . '/' . $entry;
            if (is_dir($path) && !is_link($path)) {
                self::remove(dir: $path);
                continue;
            }
            @chmod($path, 0o644);
            unlink($path);
        }
        rmdir($dir);
    }

    public static function write(string $path, string $contents): void
    {
        $dir = dirname($path);
        if (!is_dir($dir)) {
            mkdir($dir, 0o755, true);
        }
        file_put_contents($path, $contents);
    }

    # Copies a fixture under a unique namespace so that Composer does not substitute the original file.
    public static function privateCopy(string $source, string $target): void
    {
        $code = (string) file_get_contents($source);
        $unique = 'Unique' . bin2hex(random_bytes(4));
        self::write(path: $target, contents: (string) preg_replace('/namespace [^;]+;/', 'namespace ' . $unique . ';', $code, 1));
    }
}
