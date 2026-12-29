<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\Internal\SourceScanner;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\PhpProcess;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;

final class ScannerRegressionTest extends TestCase
{
    private string $tmpDir;
    private string $ns;

    protected function setUp(): void
    {
        $this->tmpDir = TempDir::create(prefix: 'scanner');
        $this->ns = 'Scan' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir . '/src');
    }

    protected function tearDown(): void
    {
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testInterpolatedBracesDoNotHideListeners(): void
    {
        $src = $this->tmpDir . '/src';
        $this->write(name: 'Shop.php', body: <<<'PHP'
            class Helper { function text($v){ return "{{$v} is open"; } }
            class Shop { #[Listen('main','Update')] public function handle(): void {} }
            PHP);
        $this->write(name: 'More.php', body: <<<'PHP'
            class More {
                public function text($v) {
                    $a = "{$v}}";
                    $b = "{$v}{";
                    $c = "{$v['x']}}{";
                    $d = <<<"TXT"
                    {{$v}
                    }
                    TXT;
                    $e = new class("{$v}{", static function () { return 1; }) { public function __construct(...$args) {} };
                    return [$a, $b, $c, $d, $e];
                }
                #[Listen(module: 'main', event: 'After')]
                public function handle(): void {}
            }
            class Next { #[Listen(module: 'main', event: 'Next')] public static function handle(): void {} }
            PHP);

        $compiler = new ManifestCompiler();
        $entries = $compiler->compile(sourceDirs: [$src]);
        self::assertSame(
            [[$this->ns . '\More', 'handle', 'After'], [$this->ns . '\Next', 'handle', 'Next'], [$this->ns . '\Shop', 'handle', 'Update']],
            array_map(static fn (array $e): array => [$e['class'], $e['method'], $e['event']], $entries),
        );

        $out = $this->tmpDir . '/events.php';
        file_put_contents($out, $compiler->export(entries: []));
        $check = PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out, '--check']);
        self::assertSame(1, $check['code'], $check['output']);

        $compile = PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out]);
        self::assertSame(0, $compile['code'], $compile['output']);
        self::assertStringStartsWith('Compiled 3 listener(s)', $compile['output']);
    }

    public function testScannerSeesEveryDeclarationAfterInterpolation(): void
    {
        $code = <<<'PHP'
            <?php
            namespace N;
            class A { function f($v) { return "{$v}{"; } }
            $x = "{{$y}";
            trait B { function g($v) { return "${v}}"; } }
            class C { use B; }
            PHP;
        $declarations = (new SourceScanner())->scan(file: 'probe.php', contents: $code);
        self::assertSame(['N\A', 'N\B', 'N\C'], array_column($declarations, 'name'));
        self::assertSame(['N\B'], $declarations[2]['traits']);
    }

    public function testTraitAliasesDoNotAddSubscriptions(): void
    {
        $this->write(name: 'Traits.php', body: <<<'PHP'
            trait Listens { #[Listen(module: 'main', event: 'OnTrait')] public function handle(): void {} }
            trait Outer { use Listens { handle as inner; } }
            class Aliased { use Listens { handle as onUpdate; } }
            class Hidden { use Listens { handle as private onUpdate; } }
            class Nested { use Outer { handle as outer; inner as deeper; } }
            class Overridden { use Listens { handle as traitHandle; } public function handle(): void { $this->traitHandle(); } }
            class Replaced {
                use Listens { handle as traitHandle; }
                #[Listen(module: 'main', event: 'OnOwn')]
                public function handle(): void { $this->traitHandle(); }
            }
            PHP);

        $entries = (new ManifestCompiler())->compile(sourceDirs: [$this->tmpDir . '/src']);
        self::assertSame(
            [
                [$this->ns . '\Replaced', 'handle', 'OnOwn'],
                [$this->ns . '\Aliased', 'handle', 'OnTrait'],
                [$this->ns . '\Hidden', 'handle', 'OnTrait'],
                [$this->ns . '\Nested', 'handle', 'OnTrait'],
            ],
            array_map(static fn (array $e): array => [$e['class'], $e['method'], $e['event']], $entries),
        );
    }

    public function testVisibilityChangeOfTheOriginalTraitMethodIsChecked(): void
    {
        $this->write(name: 'Traits.php', body: <<<'PHP'
            trait Listens { #[Listen(module: 'main', event: 'OnTrait')] public function handle(): void {} }
            class Consumer { use Listens { handle as protected; } }
            PHP);
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('must be public');
        (new ManifestCompiler())->compile(sourceDirs: [$this->tmpDir . '/src']);
    }

    public function testOwnMethodOnTheSameLineAsATraitAliasIsKept(): void
    {
        $compiler = new ManifestCompiler();
        foreach ([' ', "\n"] as $n => $separator) {
            $ns = $this->ns . 'Line' . $n;
            $src = $this->tmpDir . '/line' . $n;
            TempDir::write(path: $src . '/S.php', contents: "<?php\nnamespace {$ns};\nuse Proand\\Bitrix\\Events\\AsEventListener as L;\n"
                . 'trait T {#[L(module: "main", event: "A")] public function a(){} } class S {use T { a as b; }' . $separator . '#[L(module: "main", event: "B")] public function b(){} }' . "\n");

            $entries = $compiler->compile(sourceDirs: [$src]);
            self::assertSame(
                [[$ns . '\\S', 'a', 'A'], [$ns . '\\S', 'b', 'B']],
                array_map(static fn (array $e): array => [$e['class'], $e['method'], $e['event']], $entries),
            );

            $out = $this->tmpDir . '/line' . $n . '.php';
            file_put_contents($out, $compiler->export(entries: [$entries[0]]));
            $check = PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out, '--check']);
            self::assertSame(1, $check['code'], $check['output']);

            $compile = PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out]);
            self::assertSame(0, $compile['code'], $compile['output']);
            self::assertStringStartsWith('Compiled 2 listener(s)', $compile['output']);
            self::assertSame(0, PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out, '--check'])['code']);
        }
    }

    public function testNestedAndExcludedTraitAliasesOnOneLine(): void
    {
        $this->write(name: 'Nested.php', body: 'trait T { #[Listen(module: "main", event: "A")] public function a(){} } '
            . 'trait U { use T { a as b; } #[Listen(module: "main", event: "B")] public function b(){} } '
            . 'trait V { use T { a as b; } } '
            . 'trait W { #[Listen(module: "main", event: "W")] public function b(){} } '
            . 'class Nested { use U; } '
            . 'class Chosen { use V, W { W::b insteadof V; } } '
            . 'class Kept { use V, W { V::b insteadof W; } } '
            . 'class Same { use T { a as a; } }');

        $entries = (new ManifestCompiler())->compile(sourceDirs: [$this->tmpDir . '/src']);
        self::assertSame(
            [
                [$this->ns . '\\Chosen', 'a', 'A'],
                [$this->ns . '\\Kept', 'a', 'A'],
                [$this->ns . '\\Nested', 'a', 'A'],
                [$this->ns . '\\Same', 'a', 'A'],
                [$this->ns . '\\Nested', 'b', 'B'],
                [$this->ns . '\\Chosen', 'b', 'W'],
            ],
            array_map(static fn (array $e): array => [$e['class'], $e['method'], $e['event']], $entries),
        );
    }

    public function testAliasDeclaredInAnExternalTraitIsResolved(): void
    {
        TempDir::write(path: $this->tmpDir . '/outside/Lib.php', contents: "<?php\nnamespace {$this->ns}Lib;\nuse Proand\\Bitrix\\Events\\AsEventListener as Listen;\n"
            . 'trait T { #[Listen(module: "main", event: "A")] public function a(){} } '
            . 'trait U { use T { a as b; } #[Listen(module: "main", event: "B")] public function b(){} }');
        require_once $this->tmpDir . '/outside/Lib.php';
        $this->write(name: 'Consumer.php', body: "class Consumer { use \\{$this->ns}Lib\\U { a as c; } }");

        $entries = (new ManifestCompiler())->compile(sourceDirs: [$this->tmpDir . '/src']);
        self::assertSame(
            [[$this->ns . '\\Consumer', 'a', 'A'], [$this->ns . '\\Consumer', 'b', 'B']],
            array_map(static fn (array $e): array => [$e['class'], $e['method'], $e['event']], $entries),
        );
    }

    public function testClosureCaptureIsNotAnImport(): void
    {
        $src = $this->tmpDir . '/src';
        TempDir::write(path: $src . '/S.php', contents: "<?php\nnamespace {$this->ns};\nuse Proand\\Bitrix\\Events\\AsEventListener as L;\n"
            . <<<'PHP'
            $x = 1;
            $f = static function () use ($x) { return $x; };
            function helper() { $y = 2; return function () use (&$y) { $y++; }; }
            class S { #[L(module: "main", event: "A")] public function a(){} }
            PHP);

        $entries = (new ManifestCompiler())->compile(sourceDirs: [$src]);
        self::assertSame(
            [[$this->ns . '\\S', 'a', 'A']],
            array_map(static fn (array $e): array => [$e['class'], $e['method'], $e['event']], $entries),
        );

        $out = $this->tmpDir . '/events.php';
        $compile = PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out]);
        self::assertSame(0, $compile['code'], $compile['output']);
        self::assertSame(0, PhpProcess::cli(arguments: ['compile', '--src=' . $src, '--out=' . $out, '--check'])['code']);
    }

    private function write(string $name, string $body): void
    {
        TempDir::write(
            path: $this->tmpDir . '/src/' . $name,
            contents: "<?php\nnamespace {$this->ns};\nuse Proand\\Bitrix\\Events\\AsEventListener as Listen;\n{$body}\n",
        );
    }
}
