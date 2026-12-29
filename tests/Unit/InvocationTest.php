<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use Bitrix\Main\EventManager;
use ErrorException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\EventRegistrar;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\InvocationListeners\InvocationListener;
use Proand\Bitrix\Events\Tests\Fixtures\SpyLogger;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixEventManager.php';

final class InvocationTest extends TestCase
{
    private string $tmpDir;
    private string $manifest;

    protected function setUp(): void
    {
        EventManager::reset();
        $this->tmpDir = TempDir::create(prefix: 'invocation');
        $this->manifest = $this->tmpDir . '/events.php';
        (new ManifestCompiler())->compileToFile(sourceDirs: [__DIR__ . '/../Fixtures/InvocationListeners'], outputPath: $this->manifest);
        set_error_handler(static fn (int $level, string $message) => throw new ErrorException(message: $message, severity: $level));
    }

    protected function tearDown(): void
    {
        restore_error_handler();
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testCompiledHandlersBehaveLikeDirectCalls(): void
    {
        $cases = [
            'mixed' => [
                ['7', ['ref' => [1]]],
                ['7', ['ref' => [1]], '3', 'extra'],
                ['items' => ['ref' => [1]], 'id' => '7'],
                ['id' => '7', 'items' => ['ref' => [1]], 'step' => '2'],
                ['7', 'items' => ['ref' => [1]]],
                ['step' => '4', 'items' => ['ref' => [1]], 'id' => '2'],
                ['7'],
                ['items' => ['ref' => [1]]],
                ['7', ['ref' => [1]], 'unknown' => 1],
            ],
            'wide' => [
                ['1', ['ref' => 1], '2', '3', '4', '5', ['ref' => 2], '6', ['ref' => 3]],
                ['i' => ['ref' => 3], 'h' => '6', 'g' => ['ref' => 2], 'f' => '5', 'e' => '4', 'd' => '3', 'c' => '2', 'b' => ['ref' => 1], 'a' => '1'],
                ['1', ['ref' => 1], '2', '3', '4', '5', ['ref' => 2], '6', ['ref' => 3], '20'],
            ],
            'variadic' => [
                [['ref' => 0], '1', '2'],
                [['ref' => 0], 'x' => '3'],
                ['total' => ['ref' => 0], 'y' => '4'],
            ],
            'refVariadic' => [
                ['1', '1', '1', '1', '1', ['ref' => 0], ['ref' => 5]],
                ['1', '1', '1', '1', '1', 'k' => ['ref' => 0]],
                ['e' => '1', 'd' => '1', 'c' => '1', 'b' => '1', 'a' => '1', 'k' => ['ref' => 2]],
            ],
            'values' => [
                ['7', '8'],
                ['id' => '7', 'z' => '9'],
            ],
        ];

        foreach ($this->modes() as $mode => [$logger, $onError]) {
            EventManager::reset();
            EventRegistrar::boot(manifestPath: $this->manifest, onError: $onError, logger: $logger);
            foreach ($cases as $method => $calls) {
                foreach ($calls as $n => $call) {
                    $expected = self::observe(event: null, method: $method, call: $call);
                    foreach (['On' . ucfirst($method), 'OnLazy' . ucfirst($method)] as $event) {
                        self::assertSame($expected, self::observe(event: $event, method: $method, call: $call), $mode . ' ' . $event . ' #' . $n);
                    }
                }
            }
        }
    }

    public function testExtraDefinitionsKeepCoercionAndNamedArguments(): void
    {
        foreach ($this->modes() as $mode => [$logger, $onError]) {
            EventManager::reset();
            EventRegistrar::boot(
                manifestPath: '',
                extraDefinitions: [
                    ['module' => 'main', 'event' => 'OnCallback', 'callback' => [InvocationListener::class, 'mixed']],
                    ['module' => 'main', 'event' => 'OnLazy', 'class' => InvocationListener::class, 'method' => 'lazyMixed'],
                    ['module' => 'main', 'event' => 'OnValues', 'callback' => [InvocationListener::class, 'values']],
                ],
                onError: $onError,
                logger: $logger,
            );
            $calls = [
                ['OnCallback', 'mixed', ['7', ['ref' => [1]]]],
                ['OnCallback', 'mixed', ['7', ['ref' => [1]], 'step' => '2']],
                ['OnLazy', 'mixed', ['7', ['ref' => [1]], 'step' => '2']],
                ['OnValues', 'values', ['id' => '7', 'z' => '9']],
            ];
            foreach ($calls as $n => [$event, $method, $call]) {
                self::assertSame(
                    self::observe(event: null, method: $method, call: $call),
                    self::observe(event: $event, method: $method, call: $call),
                    $mode . ' #' . $n,
                );
            }
        }
    }

    public function testAdapterNamesDoNotCollideWithListenerParameters(): void
    {
        $ns = 'Collide' . bin2hex(random_bytes(4));
        TempDir::write(path: $this->tmpDir . '/src/Collide.php', contents: "<?php\nnamespace {$ns};\nfinal class Collide {\n"
            . "#[\\Proand\\Bitrix\\Events\\AsEventListener(module: 'main', event: 'OnCollide')]\n"
            . "public static function run(int &\$__bxEventsInvocation, int \$__bxEventsRest = 2): int { return \$__bxEventsInvocation += \$__bxEventsRest; }\n}\n");
        $path = $this->tmpDir . '/collide.php';
        (new ManifestCompiler())->compileToFile(sourceDirs: [$this->tmpDir . '/src'], outputPath: $path);
        EventRegistrar::boot(manifestPath: $path, logger: new SpyLogger());

        $value = 1;
        self::assertSame([4], EventManager::getInstance()->executeModuleEventEx(module: 'main', event: 'OnCollide', args: ['__bxEventsRest' => '3', '__bxEventsInvocation' => &$value]));
        self::assertSame(4, $value);
    }

    /**
     * @param array<array-key, mixed> $call
     * @return array{0: mixed, 1: array<array-key, mixed>}
     */
    private static function observe(?string $event, string $method, array $call): array
    {
        $args = [];
        $refs = [];
        foreach ($call as $key => $value) {
            if (is_array($value) && array_key_exists('ref', $value)) {
                $refs[$key] = $value['ref'];
                $args[$key] = &$refs[$key];
            } else {
                $args[$key] = $value;
            }
        }

        $events = EventManager::getInstance();
        if ($event === null) {
            $event = 'OnDirect';
            $events->addEventHandlerCompatible(fromModuleId: 'main', eventType: $event, callback: [InvocationListener::class, $method]);
        }
        try {
            $result = $events->executeModuleEventEx(module: 'main', event: $event, args: $args);
        } catch (Throwable $error) {
            $result = $error::class;
        } finally {
            if ($event === 'OnDirect') {
                $events->removeEventHandler(fromModuleId: 'main', eventType: $event, iEventHandlerKey: (int) array_key_last($events->handlers));
            }
        }

        return [$result, $refs];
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
        ];
    }
}
