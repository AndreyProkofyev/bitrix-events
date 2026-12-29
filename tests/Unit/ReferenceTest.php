<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use Bitrix\Main\EventManager;
use ErrorException;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\EventRegistrar;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\MixedRefListeners\MixedRefListener;
use Proand\Bitrix\Events\Tests\Fixtures\SpyLogger;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixEventManager.php';

final class ReferenceTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        EventManager::reset();
        $this->tmpDir = TempDir::create(prefix: 'mixed');
        set_error_handler(static fn (int $level, string $message) => throw new ErrorException(message: $message, severity: $level));
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testMixedReferencesInEveryFormAndObserverMode(): void
    {
        $invokable = new class {
            /**
             * @param list<int> $items
             */
            public function __invoke(int $id, array &$items): bool
            {
                $items[] = $id;

                return false;
            }
        };
        $forms = [
            'static' => ['class' => MixedRefListener::class, 'method' => 'onStatic', 'static' => true],
            'instance' => ['class' => MixedRefListener::class, 'method' => 'onInstance', 'static' => false],
            'closure' => ['callback' => static function (int $id, array &$items): bool {
                $items[] = $id;

                return false;
            }],
            'invokable' => ['callback' => $invokable],
        ];

        foreach ($this->modes() as $mode => [$logger, $onError]) {
            foreach ($forms as $form => $target) {
                EventManager::reset();
                EventRegistrar::boot(
                    manifestPath: '',
                    extraDefinitions: [['module' => 'main', 'event' => 'OnMixed'] + $target],
                    onError: $onError,
                    logger: $logger,
                );
                $this->assertForwarded(event: 'OnMixed', label: $form . '/' . $mode);
            }
        }
    }

    public function testMixedReferencesOfCompiledListeners(): void
    {
        $path = $this->tmpDir . '/events.php';
        $entries = (new ManifestCompiler())->compileToFile(sourceDirs: [__DIR__ . '/../Fixtures/MixedRefListeners'], outputPath: $path);
        self::assertSame(['vr', 'vr'], array_column($entries, 'references'));

        foreach ($this->modes() as $mode => [$logger, $onError]) {
            EventManager::reset();
            EventRegistrar::boot(manifestPath: $path, onError: $onError, logger: $logger);
            $this->assertForwarded(event: 'OnStatic', label: $mode);
            $this->assertForwarded(event: 'OnInstance', label: $mode);
        }
    }

    public function testOptionalAndVariadicReferences(): void
    {
        $seen = null;
        $listeners = [
            'OnOptional' => static function (array &$items, int $step = 10) use (&$seen): void {
                $seen = $step;
                $items[] = $step;
            },
            'OnOptionalRef' => static function (int $id, ?array &$items = null) use (&$seen): void {
                $seen = $items === null ? 'default' : 'given';
            },
            'OnVariadic' => static function (int $id, mixed &...$rest): void {
                foreach (array_keys($rest) as $key) {
                    $rest[$key] += $id;
                }
            },
        ];
        $definitions = [];
        foreach ($listeners as $event => $callback) {
            $definitions[] = ['module' => 'main', 'event' => $event, 'callback' => $callback];
        }
        EventRegistrar::boot(manifestPath: '', extraDefinitions: $definitions, logger: new SpyLogger());
        $events = EventManager::getInstance();

        $items = [];
        $events->executeModuleEventEx(module: 'main', event: 'OnOptional', args: [&$items]);
        self::assertSame([10], $items);

        $events->executeModuleEventEx(module: 'main', event: 'OnOptionalRef', args: [1]);
        self::assertSame('default', $seen);

        $a = 1;
        $b = 2;
        $events->executeModuleEventEx(module: 'main', event: 'OnVariadic', args: [10, &$a, &$b]);
        self::assertSame([11, 12], [$a, $b]);
    }

    public function testUnsupportedLayoutIsRejectedBeforeRegistration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('extraDefinitions[0].callback');
        try {
            EventRegistrar::boot(
                manifestPath: '',
                extraDefinitions: [['module' => 'main', 'event' => 'OnWide', 'callback' => static function ($a, $b, $c, $d, $e, $f, &$g): void {}]],
                logger: new SpyLogger(),
            );
        } finally {
            self::assertSame([], EventManager::getInstance()->handlers);
        }
    }

    private function assertForwarded(string $event, string $label): void
    {
        $events = EventManager::getInstance();
        $items = [1];
        self::assertSame([false], $events->executeModuleEventEx(module: 'main', event: $event, args: [7, &$items]), $label);
        self::assertSame([1, 7], $items, $label);

        self::assertSame([false], $events->executeModuleEventEx(module: 'main', event: $event, args: [8, &$items, 'extra']), $label);
        self::assertSame([1, 7, 8], $items, $label);
    }

    /**
     * @return array<string, array{0: SpyLogger|null, 1: \Closure|null}>
     */
    private function modes(): array
    {
        $fail = static function (Throwable $error): void {
            throw $error;
        };

        return [
            'plain' => [null, null],
            'logger' => [new SpyLogger(), null],
            'onError' => [null, $fail],
            'both' => [new SpyLogger(), $fail],
        ];
    }
}
