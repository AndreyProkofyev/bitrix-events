<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\Tests\Fixtures\PhpProcess;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;

final class CliCompileTest extends TestCase
{
    private string $tmpDir;
    private string $outPath;
    private string $src;

    protected function setUp(): void
    {
        $this->tmpDir = TempDir::create(prefix: 'cli');
        $this->outPath = $this->tmpDir . '/events.php';
        $this->src = (string) realpath(__DIR__ . '/../Fixtures/ValidListeners');
    }

    protected function tearDown(): void
    {
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testCliCompilesAndChecksManifest(): void
    {
        $compile = PhpProcess::cli(arguments: ['compile', '--src=' . $this->src, '--out=' . $this->outPath]);
        self::assertSame(0, $compile['code'], $compile['output']);
        self::assertFileExists($this->outPath);

        $check = PhpProcess::cli(arguments: ['compile', '--src=' . $this->src, '--out=' . $this->outPath, '--check']);
        self::assertSame(0, $check['code'], $check['output']);

        # Corrupt manifest -> --check must fail with exit code 1 and keep the file.
        file_put_contents($this->outPath, "<?php return [];\n");
        $stale = PhpProcess::cli(arguments: ['compile', '--src=' . $this->src, '--out=' . $this->outPath, '--check']);
        self::assertSame(1, $stale['code']);
        self::assertStringContainsString('bitrix-events compile --src=' . $this->src . ' --out=' . $this->outPath, $stale['output']);
        self::assertSame("<?php return [];\n", file_get_contents($this->outPath));
    }

    public function testRepeatedSourceDirsAndMissingArtifact(): void
    {
        $args = ['compile', '--src=' . $this->src, '--src=' . realpath(__DIR__ . '/../Fixtures/RefListeners'), '--out=' . $this->outPath];
        self::assertSame(1, PhpProcess::cli(arguments: [...$args, '--check'])['code']);
        self::assertFileDoesNotExist($this->outPath);

        $compile = PhpProcess::cli(arguments: $args);
        self::assertStringContainsString('Compiled 6 listener(s)', $compile['output']);
        $first = file_get_contents($this->outPath);
        PhpProcess::cli(arguments: $args);
        self::assertSame($first, file_get_contents($this->outPath));
    }

    public function testUsageAndFailures(): void
    {
        self::assertSame(0, PhpProcess::cli(arguments: ['--help'])['code']);
        foreach ([['build'], ['compile', '--src=' . $this->src], ['compile', '--out=' . $this->outPath], ['compile', '--src=', '--out=' . $this->outPath], ['compile', '--nope']] as $arguments) {
            self::assertSame(2, PhpProcess::cli(arguments: $arguments)['code'], implode(' ', $arguments));
        }
        self::assertSame(1, PhpProcess::cli(arguments: ['compile', '--src=' . $this->tmpDir . '/none', '--out=' . $this->outPath])['code']);
        self::assertSame(1, PhpProcess::cli(arguments: ['compile', '--src=' . $this->tmpDir . '/none', '--out=' . $this->outPath, '--check'])['code']);
    }

    public function testManifestPathMustBeALocalPhpFile(): void
    {
        foreach (['/listeners.inc', '/nested/listeners', '/listeners.php.txt', '/listeners.php/'] as $name) {
            $out = $this->tmpDir . $name;
            foreach ([[], ['--check']] as $mode) {
                $result = PhpProcess::cli(arguments: ['compile', '--src=' . $this->src, '--out=' . $out, ...$mode]);
                self::assertSame(1, $result['code'], $result['output']);
                self::assertStringContainsString('must be a local .php file', $result['output']);
            }
            self::assertFileDoesNotExist($out);
        }
        self::assertDirectoryDoesNotExist($this->tmpDir . '/nested');

        self::assertSame(0, PhpProcess::cli(arguments: ['compile', '--src=' . $this->src, '--out=' . $this->outPath])['code']);
        $stale = $this->tmpDir . '/listeners.inc';
        copy($this->outPath, $stale);
        $check = PhpProcess::cli(arguments: ['compile', '--src=' . $this->src, '--out=' . $stale, '--check']);
        self::assertSame(1, $check['code'], $check['output']);

        $link = $this->tmpDir . '/link.php';
        symlink($stale, $link);
        $check = PhpProcess::cli(arguments: ['compile', '--src=' . $this->src, '--out=' . $link, '--check']);
        self::assertSame(1, $check['code'], $check['output']);
    }

    public function testUnreadableSourceKeepsThePreviousManifest(): void
    {
        $src = $this->tmpDir . '/src';
        $file = $src . '/Same.php';
        TempDir::write(path: $file, contents: "<?php\nnamespace CliSame;\nuse Proand\\Bitrix\\Events\\AsEventListener;\nfinal class Same { #[AsEventListener(module: 'main', event: 'OnSame')] public static function run(): void {} }\n");
        $args = ['compile', '--src=' . $src, '--out=' . $this->outPath];
        self::assertSame(0, PhpProcess::cli(arguments: $args)['code']);
        $previous = file_get_contents($this->outPath);

        chmod($file, 0);
        clearstatcache();
        if (is_readable($file)) {
            self::markTestSkipped('The current user can read files without permissions.');
        }
        foreach ([$args, [...$args, '--check']] as $arguments) {
            $result = PhpProcess::cli(arguments: $arguments);
            self::assertSame(1, $result['code'], $result['output']);
            self::assertStringContainsString('Cannot read source file', $result['output']);
            self::assertSame($previous, file_get_contents($this->outPath));
        }
    }

    public function testComposerProxyAutoloadPath(): void
    {
        $package = $this->tmpDir . '/checkout/deep/package';
        TempDir::write(path: $package . '/bin/bitrix-events', contents: (string) file_get_contents(__DIR__ . '/../../bin/bitrix-events'));
        $proxy = $this->tmpDir . '/app/vendor/bin/bitrix-events';
        $autoload = var_export((string) realpath(__DIR__ . '/../../vendor/autoload.php'), true);
        TempDir::write(path: $proxy, contents: "<?php\n\$GLOBALS['_composer_autoload_path'] = {$autoload};\nreturn include " . var_export($package . '/bin/bitrix-events', true) . ";\n");

        self::assertSame(1, PhpProcess::run(arguments: [$package . '/bin/bitrix-events', '--help'])['code']);
        $result = PhpProcess::run(arguments: [$proxy, 'compile', '--src=' . $this->src, '--out=' . $this->outPath]);
        self::assertSame(0, $result['code'], $result['output']);
    }
}
