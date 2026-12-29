<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\PhpProcess;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\ShopListeners;
use RuntimeException;
use Throwable;

final class DiscoveryTest extends TestCase
{
    private string $tmpDir;
    private string $ns;

    protected function setUp(): void
    {
        $this->tmpDir = TempDir::create(prefix: 'discovery');
        $this->ns = 'Ns' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/src');
    }

    protected function tearDown(): void
    {
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testTraitConsumersInSeparateFilesRegardlessOfComments(): void
    {
        foreach (['', '# AsEventListener'] as $i => $comment) {
            $ns = $this->ns . 'x' . $i;
            $src = $this->tmpDir . '/src' . $i;
            $this->source(name: 'Traits/Listens.php', body: "trait Listens { #[Listen(module: 'main', event: 'OnTrait')] public function handle(): void {} }", use: 'Listen', ns: $ns, dir: $src);
            $this->source(name: 'Traits/Outer.php', body: 'trait Outer { use Listens; }', ns: $ns, dir: $src);
            $this->source(name: 'A/First.php', body: "{$comment}\nfinal class First { use \\{$ns}\\Traits\\Listens; }", ns: $ns, dir: $src);
            $this->source(name: 'A/Second.php', body: "use {$ns}\\Traits\\{Outer as Imported};\nfinal class Second { use Imported; }", ns: $ns, dir: $src);

            $entries = (new ManifestCompiler())->compile(sourceDirs: [$src]);
            self::assertSame([$ns . '\\A\\First', $ns . '\\A\\Second'], array_column($entries, 'class'));
            self::assertSame(['OnTrait', 'OnTrait'], array_column($entries, 'event'));
        }
    }

    public function testAliasesAndNonDeclarations(): void
    {
        $this->source(name: 'Aliased.php', body: <<<'PHP'
            use \Proand\Bitrix\Events\AsEventListener as On;
            final class Aliased
            {
                #[On(module: 'main', event: 'OnAlias')]
                public static function run(): void
                {
                    $name = Aliased::class . (new self())::class . self::class;
                    $x = new class {};
                    $y = new readonly class {};
                }
            }
            PHP);
        $this->source(name: 'Grouped.php', body: "use Proand\\Bitrix\\Events\\{AsEventListener as Group, EventContext};\n#[Group(module: 'main', event: 'OnGroup', contexts: [EventContext::Cli])]\nclass Grouped { public function __invoke(): void {} }");
        $this->source(name: 'Other.php', body: "#[\\Attribute]\nfinal class Other {}");
        $this->source(name: 'Full.php', body: 'class Full { #[Other, \\' . \Proand\Bitrix\Events\AsEventListener::class . '(module: \'main\', event: \'OnFull\')] public function x(): void {} }');

        $entries = (new ManifestCompiler())->compile(sourceDirs: [$this->tmpDir . '/src']);
        self::assertSame(['OnAlias', 'OnFull', 'OnGroup'], array_column($entries, 'event'));
    }

    public function testUnsupportedDeclarationsAreDiagnosed(): void
    {
        $listen = "#[Listen(module: 'main', event: 'OnX')]";
        $cases = [
            'enum' => ["E.php" => "enum E { case A; {$listen} public static function run(): void {} }"],
            'interface' => ["I.php" => "interface I { {$listen} public function run(): void; }"],
            'anonymous class' => ["N.php" => "class N { public function run() { return new class { {$listen} public function z(): void {} }; } }"],
            'trait' => ["T.php" => "{$listen} trait T { public function __invoke(): void {} }"],
            'no class in the source directories uses it' => ["U.php" => "trait U { {$listen} public function run(): void {} }"],
            'empty event name' => ["M.php" => "class M { #[Listen(module: 'main', event: ' ')] public function run(): void {} }"],
            'non-empty list of EventContext' => ["C.php" => "class C { #[Listen(module: 'main', event: 'OnX', contexts: [])] public function run(): void {} }"],
            'abstract class' => ["B.php" => "abstract class B { {$listen} public function run(): void {} }"],
            'constructor or destructor' => ["D.php" => "class D { {$listen} public function __construct() {} }"],
        ];
        $i = 0;
        foreach ($cases as $expected => $files) {
            $i++;
            $dir = $this->tmpDir . '/case' . $i;
            foreach ($files as $file => $body) {
                $this->source(name: $file, body: $body, use: 'Listen', ns: $this->ns . 'c' . $i, dir: $dir);
            }
            try {
                (new ManifestCompiler())->compile(sourceDirs: [$dir]);
                self::fail('Expected diagnostics: ' . $expected);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString($expected, $error->getMessage());
            }
        }
    }

    public function testConflictingDeclarationsInAnyOrderKeepTheArtifact(): void
    {
        $compiler = new ManifestCompiler();
        $this->source(name: 'Same.php', body: "class Same { #[Listen(module: 'main', event: 'D1')] public function run(): void {} }", use: 'Listen', dir: $this->tmpDir . '/one');
        $this->source(name: 'Same.php', body: "class Same { #[Listen(module: 'main', event: 'D2')] public function run(): void {} }", use: 'Listen', dir: $this->tmpDir . '/two');
        $out = $this->tmpDir . '/events.php';
        file_put_contents($out, 'previous');

        foreach ([['one', 'two'], ['two', 'one']] as [$a, $b]) {
            try {
                $compiler->compileToFile(sourceDirs: [$this->tmpDir . '/' . $a, $this->tmpDir . '/' . $b], outputPath: $out);
                self::fail('Expected conflict');
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('Conflicting declarations', $error->getMessage());
            }
            self::assertSame('previous', file_get_contents($out));
        }

        self::assertCount(1, $compiler->compile(sourceDirs: [$this->tmpDir . '/one', $this->tmpDir . '/one']));
    }

    public function testLoadedClassMustComeFromTheScannedFile(): void
    {
        copy(__DIR__ . '/../Fixtures/ValidListeners/ShopListeners.php', $this->tmpDir . '/src/ShopListeners.php');
        class_exists(ShopListeners::class);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage(ShopListeners::class . ' is loaded from');
        (new ManifestCompiler())->compile(sourceDirs: [$this->tmpDir . '/src']);
    }

    public function testUnreadableSourceAndEmptyDirectory(): void
    {
        $compiler = new ManifestCompiler();
        $out = $this->tmpDir . '/events.php';
        self::assertSame([], $compiler->compileToFile(sourceDirs: [$this->tmpDir . '/src'], outputPath: $out));
        $previous = file_get_contents($out);

        $file = $this->source(name: 'Locked.php', body: "class Locked { #[Listen(module: 'main', event: 'OnL')] public function run(): void {} }", use: 'Listen');
        chmod($file, 0);
        clearstatcache();
        if (is_readable($file)) {
            self::markTestSkipped('The current user can read files without permissions.');
        }
        foreach ([
            static fn (): array => $compiler->compileToFile(sourceDirs: [dirname($file)], outputPath: $out),
            static fn (): bool => $compiler->isUpToDate(sourceDirs: [dirname($file)], manifestPath: $out),
        ] as $action) {
            try {
                $action();
                self::fail('Expected read error');
            } catch (RuntimeException $error) {
                self::assertStringContainsString($file, $error->getMessage());
            }
            self::assertSame($previous, file_get_contents($out));
        }
    }

    public function testChangedSourceIsDetectedByAFreshProcess(): void
    {
        $src = $this->tmpDir . '/src';
        $file = $this->source(name: 'Changing.php', body: "class Changing { #[Listen(module: 'main', event: 'Old')] public static function run(): void {} }", use: 'Listen');
        $out = $this->tmpDir . '/events.php';
        $compiler = new ManifestCompiler();
        $compiler->compileToFile(sourceDirs: [$src], outputPath: $out);
        $previous = file_get_contents($out);

        file_put_contents($file, str_replace("'Old'", "'New'", (string) file_get_contents($file)));
        try {
            $compiler->isUpToDate(sourceDirs: [$src], manifestPath: $out);
            self::fail('Expected in-process boundary error');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('new process', $error->getMessage());
        }

        $check = PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out, '--check']);
        self::assertSame(1, $check['code'], $check['output']);
        self::assertSame($previous, file_get_contents($out));
    }

    public function testWriteFailureLeavesNoTemporaryFile(): void
    {
        $out = $this->tmpDir . '/taken.php';
        mkdir($out . '/inner', 0o755, true);
        try {
            (new ManifestCompiler())->compileToFile(sourceDirs: [$this->tmpDir . '/src'], outputPath: $out);
            self::fail('Expected write failure');
        } catch (Throwable) {
        }
        self::assertSame([], glob($this->tmpDir . '/taken.php.tmp.*'));
    }

    private function source(string $name, string $body, ?string $use = null, ?string $ns = null, ?string $dir = null): string
    {
        $path = ($dir ?? $this->tmpDir . '/src') . '/' . $name;
        $folder = dirname($name);
        $namespace = ($ns ?? $this->ns) . ($folder === '.' ? '' : '\\' . str_replace('/', '\\', $folder));
        $import = $use === null ? '' : "use Proand\\Bitrix\\Events\\AsEventListener as {$use};\n";
        TempDir::write(path: $path, contents: "<?php\nnamespace {$namespace};\n{$import}{$body}\n");

        return $path;
    }
}
