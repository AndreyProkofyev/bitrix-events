<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\LazyAuditListener;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\ShopListeners;

final class ManifestCompilerTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        $this->tmpDir = sys_get_temp_dir() . '/bitrix-events-test-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
    }

    protected function tearDown(): void
    {
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testCompilesDeterministicallySortedManifest(): void
    {
        $compiler = new ManifestCompiler();
        $entries = $compiler->compile(sourceDirs: [__DIR__ . '/../Fixtures/ValidListeners']);

        self::assertCount(5, $entries);

        # Sorted by sort asc, module, event, class, method.
        self::assertSame('sale', $entries[0]['module']);
        self::assertSame('OnSaleOrderSaved', $entries[0]['event']);
        self::assertSame(50, $entries[0]['sort']);
        self::assertFalse($entries[0]['compatible']);
        self::assertTrue($entries[0]['static']);
        self::assertSame(['public', 'admin'], $entries[0]['contexts']);

        self::assertSame('main', $entries[1]['module']);
        self::assertSame('OnAdminContextMenuShow', $entries[1]['event']);
        self::assertSame(ShopListeners::class, $entries[1]['class']);
        self::assertSame('addPreviewButton', $entries[1]['method']);
        self::assertSame(['admin'], $entries[1]['contexts']);

        self::assertSame('iblock', $entries[2]['module']);
        self::assertSame('OnAfterIBlockElementDelete', $entries[2]['event']);
        self::assertSame(LazyAuditListener::class, $entries[2]['class']);
        self::assertSame('__invoke', $entries[2]['method']);
        self::assertFalse($entries[2]['static']);
        self::assertSame(['admin', 'cli'], $entries[2]['contexts']);

        self::assertSame('iblock', $entries[3]['module']);
        self::assertSame('OnAfterIBlockElementUpdate', $entries[3]['event']);

        self::assertSame('main', $entries[4]['module']);
        self::assertSame('OnUserLogin', $entries[4]['event']);
        self::assertSame(1000, $entries[4]['sort']);
        self::assertSame(['public'], $entries[4]['contexts']);
    }

    public function testCompileToFileAndIsUpToDate(): void
    {
        $compiler = new ManifestCompiler();
        $manifestPath = $this->tmpDir . '/events.php';
        $srcDir = __DIR__ . '/../Fixtures/ValidListeners';

        self::assertFalse($compiler->isUpToDate(sourceDirs: [$srcDir], manifestPath: $manifestPath));

        $entries = $compiler->compileToFile(sourceDirs: [$srcDir], outputPath: $manifestPath);
        self::assertCount(5, $entries);
        self::assertFileExists($manifestPath);
        self::assertTrue($compiler->isUpToDate(sourceDirs: [$srcDir], manifestPath: $manifestPath));

        $loaded = require $manifestPath;
        self::assertSame(2, $loaded['schema']);
        foreach ($loaded['listeners'] as $i => $listener) {
            $entry = $entries[$i];
            unset($entry['parameters']);
            if ($entry['references'] !== '') {
                self::assertInstanceOf(\Closure::class, $listener['adapter']);
                unset($listener['adapter']);
            }
            self::assertSame($entry, $listener);
        }

        file_put_contents($manifestPath, "<?php return [];\n");
        self::assertFalse($compiler->isUpToDate(sourceDirs: [$srcDir], manifestPath: $manifestPath));
    }

    public function testRejectsPrivateListenerMethod(): void
    {
        $compiler = new ManifestCompiler();
        $dir = $this->tmpDir . '/priv';
        mkdir($dir, 0775, true);
        TempDir::privateCopy(source: __DIR__ . '/../Fixtures/InvalidListeners/PrivateMethodListener.php', target: $dir . '/PrivateMethodListener.php');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be public');
        $compiler->compile(sourceDirs: [$dir]);
    }

    public function testRejectsClassListenerWithoutInvoke(): void
    {
        $compiler = new ManifestCompiler();
        $dir = $this->tmpDir . '/noinvoke';
        mkdir($dir, 0775, true);
        TempDir::privateCopy(source: __DIR__ . '/../Fixtures/InvalidListeners/MissingInvokeListener.php', target: $dir . '/MissingInvokeListener.php');

        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('__invoke');
        $compiler->compile(sourceDirs: [$dir]);
    }

    public function testRejectsMissingSourceDirectory(): void
    {
        $compiler = new ManifestCompiler();

        $this->expectException(InvalidArgumentException::class);
        $compiler->compile(sourceDirs: [$this->tmpDir . '/does-not-exist']);
    }
}
