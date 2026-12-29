<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\Tests\Fixtures\PhpProcess;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;

final class FreshProcessTest extends TestCase
{
    public function testRegistrationAutoloadsOnDemandAndReusesOneService(): void
    {
        $dir = TempDir::create(prefix: 'fresh');
        try {
            $classes = $dir . '/classes';
            $header = "<?php\nnamespace App;\nuse Proand\\Bitrix\\Events\\{AsEventListener, EventContext};\n";
            TempDir::write(path: $classes . '/Audit.php', contents: $header . <<<'PHP'
                #[AsEventListener(module: 'iblock', event: 'OnAfterIBlockElementUpdate', contexts: [EventContext::Admin])]
                #[AsEventListener(module: 'iblock', event: 'OnAfterIBlockElementDelete', contexts: [EventContext::Admin])]
                final class Audit
                {
                    public static int $created = 0;
                    public static array $handled = [];
                    public function __construct(private readonly string $channel) { self::$created++; }
                    public function __invoke(string $payload): void { self::$handled[] = $this->channel . ':' . $payload; }
                }
                PHP);
            TempDir::write(path: $classes . '/Storefront.php', contents: $header . <<<'PHP'
                final class Storefront
                {
                    #[AsEventListener(module: 'main', event: 'OnProlog', contexts: [EventContext::Public])]
                    public static function run(): void {}
                }
                PHP);
            TempDir::write(path: $classes . '/Existing.php', contents: "<?php\nnamespace App;\nfinal class Existing {}\n");
            TempDir::write(path: $classes . '/Invalidator.php', contents: <<<'PHP'
                <?php
                namespace App;
                final class Invalidator
                {
                    public int $calls = 0;
                    public function eventDefinitions(): array
                    {
                        return [['module' => 'iblock', 'event' => 'OnAfterIBlockElementUpdate', 'callback' => function (): void { $this->calls++; }, 'contexts' => ['admin']]];
                    }
                }
                PHP);
            $manifest = $dir . '/events.php';
            $compile = PhpProcess::cli(arguments: ['compile', '--src=' . $classes, '--out=' . $manifest]);
            self::assertSame(0, $compile['code'], $compile['output']);

            $run = PhpProcess::run(arguments: [__DIR__ . '/../Fixtures/Process/register.php', $classes, $manifest]);
            self::assertSame(0, $run['code'], $run['output']);
            self::assertSame([
                'count' => 3,
                'afterRegister' => ['loaded' => ['App\\Existing', 'App\\Invalidator', 'App\\Audit'], 'audits' => 0, 'resolver' => 0],
                'audits' => 1,
                'resolver' => 1,
                'handled' => ['audit:one', 'audit:two'],
                'services' => ['App\\Existing', 'App\\Invalidator', 'App\\Audit'],
                'invalidated' => 1,
                'existing' => 'App\\Existing',
            ], json_decode($run['output'], true, flags: JSON_THROW_ON_ERROR));
        } finally {
            TempDir::remove(dir: $dir);
        }
    }

    public function testStorefrontExample(): void
    {
        $root = dirname(__DIR__, 2);
        $dir = TempDir::create(prefix: 'storefront');
        try {
            $sources = $root . '/examples/storefront/local/classes';
            $manifest = $dir . '/events.php';
            self::assertSame(0, PhpProcess::cli(arguments: ['compile', '--src=' . $sources, '--out=' . $manifest])['code']);
            $run = PhpProcess::run(arguments: [__DIR__ . '/../Fixtures/Process/storefront.php', $manifest]);
            self::assertSame(0, $run['code'], $run['output']);
            self::assertSame('2 3 2', trim($run['output']));
        } finally {
            TempDir::remove(dir: $dir);
        }
    }
}
