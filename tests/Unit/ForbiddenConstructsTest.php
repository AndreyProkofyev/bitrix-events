<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\Tests\Fixtures\PhpProcess;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;

final class ForbiddenConstructsTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = TempDir::create(prefix: 'forbidden');
    }

    protected function tearDown(): void
    {
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testOnlyTheAuditedLoaderStatementPasses(): void
    {
        $root = dirname(__DIR__, 2);
        $script = $root . '/.github/scripts/check-forbidden.php';
        $current = PhpProcess::run(arguments: [$script]);
        self::assertSame(0, $current['code'], $current['output']);

        $copy = $this->tmpDir . '/.github/scripts/check-forbidden.php';
        TempDir::write(path: $copy, contents: (string) file_get_contents($script));
        $loader = (string) file_get_contents($root . '/src/Internal/TrustedFile.php');
        $target = $this->tmpDir . '/src/Internal/TrustedFile.php';

        TempDir::write(path: $target, contents: $loader);
        self::assertSame(0, PhpProcess::run(arguments: [$copy])['code']);

        foreach ([
            'return require $file . ".php";',
            'return require $path;',
            'return require $file; require $file;',
            '$value = require $file; return $value;',
            'return require($file);',
            'return include $file;',
            'return $flag ? 1 : require $file;',
        ] as $statement) {
            $changed = str_replace('return require $file;', $statement, $loader);
            self::assertNotSame($loader, $changed);
            file_put_contents($target, $changed);
            $result = PhpProcess::run(arguments: [$copy]);
            self::assertSame(1, $result['code'], $statement);
            self::assertStringContainsString('Unexpected file inclusions', $result['output']);
        }
    }
}
