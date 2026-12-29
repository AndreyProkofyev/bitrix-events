<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use Bitrix\Main\EventResult;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\EventContext;
use Proand\Bitrix\Events\EventRegistrar;
use Proand\Bitrix\Events\Internal\TrustedFile;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\SpyLogger;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\ShopListeners;
use RuntimeException;

require_once __DIR__ . '/../Fixtures/BitrixEventManager.php';

final class ContractRegressionTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        EventManager::reset();
        $this->tmpDir = TempDir::create(prefix: 'contract');
    }

    protected function tearDown(): void
    {
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testUnconfirmedRollbackBlocksAnotherRegistration(): void
    {
        foreach (['false', 'throw'] as $refusal) {
            EventManager::reset();
            $events = EventManager::getInstance();
            $logger = new SpyLogger();
            $registrar = new EventRegistrar(
                manifestPath: '',
                extraDefinitions: [
                    ['module' => 'main', 'event' => 'OnA', 'callback' => static fn (): null => null],
                    ['module' => 'main', 'event' => 'OnB', 'callback' => static fn (): null => null],
                ],
                logger: $logger,
            );
            $events->failOnAdd = 2;
            $events->refuseRemoval = $refusal;
            try {
                $registrar->register();
                self::fail('Expected manager failure');
            } catch (RuntimeException $error) {
                self::assertSame('Event manager refused the handler', $error->getMessage());
            }
            self::assertSame([['removed' => 0, 'failed' => 1]], array_column($logger->at(level: 'warning'), 'context'));
            self::assertSame([0], array_keys($events->handlers));

            $events->refuseRemoval = null;
            try {
                $registrar->register();
                self::fail('Expected blocked registration');
            } catch (RuntimeException $error) {
                self::assertStringContainsString('Registration is blocked', $error->getMessage());
            }
            self::assertSame([0], array_keys($events->handlers));
            self::assertFalse($registrar->isRegistered());

            self::assertTrue($events->removeEventHandler(fromModuleId: 'main', eventType: 'OnA', iEventHandlerKey: 0));
            self::assertFalse($events->removeEventHandler(fromModuleId: 'main', eventType: 'OnA', iEventHandlerKey: 0));
        }
    }

    public function testUnconfirmedRollbackBlocksEveryRegistrarOfTheProcess(): void
    {
        $definitions = [
            ['module' => 'main', 'event' => 'OnA', 'callback' => static fn (): null => null],
            ['module' => 'main', 'event' => 'OnB', 'callback' => static fn (): null => null],
        ];
        foreach (['false', 'throw'] as $refusal) {
            EventManager::reset();
            $events = EventManager::getInstance();
            $events->failOnAdd = 2;
            $events->refuseRemoval = $refusal;
            try {
                EventRegistrar::boot(manifestPath: '', extraDefinitions: $definitions);
                self::fail('Expected manager failure');
            } catch (RuntimeException $error) {
                self::assertSame('Event manager refused the handler', $error->getMessage());
            }
            $events->refuseRemoval = null;

            $another = new EventRegistrar(manifestPath: '', extraDefinitions: $definitions);
            foreach ([
                static fn (): EventRegistrar => EventRegistrar::boot(manifestPath: '', extraDefinitions: $definitions),
                $another->register(...),
            ] as $retry) {
                try {
                    $retry();
                    self::fail('Expected blocked registration');
                } catch (RuntimeException $error) {
                    self::assertStringContainsString('Registration is blocked', $error->getMessage());
                }
                self::assertSame(['OnA'], array_column($events->handlers, 'event'));
            }
            self::assertFalse($another->isRegistered());
        }
    }

    public function testConfirmedRollbackAllowsAnotherRegistrar(): void
    {
        $definitions = [
            ['module' => 'main', 'event' => 'OnA', 'callback' => static fn (): null => null],
            ['module' => 'main', 'event' => 'OnB', 'callback' => static fn (): null => null],
        ];
        $events = EventManager::getInstance();
        $events->failOnAdd = 2;
        try {
            EventRegistrar::boot(manifestPath: '', extraDefinitions: $definitions);
            self::fail('Expected manager failure');
        } catch (RuntimeException $error) {
            self::assertSame('Event manager refused the handler', $error->getMessage());
        }
        self::assertSame([], $events->handlers);

        $registrar = EventRegistrar::boot(manifestPath: '', extraDefinitions: $definitions);
        self::assertSame(2, $registrar->registeredCount());
        self::assertSame(['OnA', 'OnB'], array_column($events->handlers, 'event'));
    }

    public function testMalformedTargetsAreRejectedInInactiveContexts(): void
    {
        class_exists(ShopListeners::class);
        $base = ['module' => 'main', 'event' => 'OnX', 'contexts' => ['public']];
        $cases = [
            ['callback', ['callback' => [[], []]]],
            ['callback', ['callback' => '']],
            ['callback', ['callback' => new \stdClass()]],
            ['callback', ['callback' => [new \stdClass(), 'run']]],
            ['callback', ['callback' => ['Shop\\Listener', '']]],
            ['callback', ['callback' => 'Shop\\Listener::']],
            ['callback', ['callback' => ['a' => 'Shop\\Listener', 'b' => 'run']]],
            ['callback', ['callback' => [ShopListeners::class, 'missingMethod']]],
            ['class', ['class' => '\\', 'method' => 'run']],
            ['class', ['class' => '\\\\Shop\\Listener', 'method' => 'run']],
            ['method', ['class' => 'Shop\\Listener', 'method' => 'run()']],
        ];
        foreach ($cases as $n => [$field, $target]) {
            try {
                EventRegistrar::boot(
                    manifestPath: '',
                    extraDefinitions: [['module' => 'main', 'event' => 'OnFirst', 'callback' => static fn (): null => null], $base + $target],
                    contextDetector: static fn (): EventContext => EventContext::Cli,
                );
                self::fail('Expected rejection #' . $n);
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith('extraDefinitions[1].' . $field . ':', $error->getMessage());
            }
            self::assertSame([], EventManager::getInstance()->handlers);
        }

        $loaded = false;
        $autoload = static function (string $class) use (&$loaded): void {
            $loaded = $loaded || str_starts_with($class, 'Inactive\\');
        };
        spl_autoload_register($autoload);
        try {
            $registrar = EventRegistrar::boot(
                manifestPath: '',
                extraDefinitions: [
                    $base + ['callback' => ['Inactive\\Listener', 'run']],
                    $base + ['callback' => '\\Inactive\\Listener::run'],
                    $base + ['class' => '\\Inactive\\Listener', 'method' => 'run'],
                ],
                contextDetector: static fn (): EventContext => EventContext::Cli,
            );
            self::assertSame(0, $registrar->registeredCount());
            self::assertFalse($loaded);
        } finally {
            spl_autoload_unregister($autoload);
        }
    }

    public function testStaleInstanceTargetsAreRejectedBeforeSubscription(): void
    {
        $ns = 'Stale' . bin2hex(random_bytes(4));
        TempDir::write(path: $this->tmpDir . '/src/Stale.php', contents: "<?php\nnamespace {$ns};\nfinal class Stale {\n"
            . "#[\\Proand\\Bitrix\\Events\\AsEventListener(module: 'main', event: 'OnStale')]\n"
            . "public function go(): void {}\nprivate function hidden(): void {}\nprotected function guarded(): void {}\npublic static function shared(): void {}\n}\n");
        $compiler = new ManifestCompiler();
        $entry = $compiler->compile(sourceDirs: [$this->tmpDir . '/src'])[0];

        foreach (['hidden' => 'method', 'guarded' => 'method', '__construct' => 'method', 'shared' => 'static'] as $method => $field) {
            $path = $this->tmpDir . '/' . $method . '.php';
            file_put_contents($path, $compiler->export(entries: [$entry, ['method' => $method] + $entry]));
            try {
                EventRegistrar::boot(manifestPath: $path);
                self::fail('Expected rejection of ' . $method);
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith('manifest[1].' . $field . ':', $error->getMessage());
            }
            self::assertSame([], EventManager::getInstance()->handlers);
        }
    }

    public function testStaleStaticTargetsDoNotReachCallStatic(): void
    {
        $ns = 'StaleStatic' . bin2hex(random_bytes(4));
        TempDir::write(path: $this->tmpDir . '/src/Magic.php', contents: "<?php\nnamespace {$ns};\nfinal class Magic {\n"
            . "#[\\Proand\\Bitrix\\Events\\AsEventListener(module: 'main', event: 'OnMagic')]\n"
            . "public static function go(): string { return 'go'; }\n"
            . "private static function handle() {}\nprotected static function guarded() {}\npublic function instance() {}\n"
            . "public static function __callStatic(\$name, \$args) { return 'magic'; }\n}\n");
        $compiler = new ManifestCompiler();
        $entry = $compiler->compile(sourceDirs: [$this->tmpDir . '/src'])[0];
        self::assertTrue($entry['static']);

        foreach (['handle' => 'method', 'guarded' => 'method', 'instance' => 'static'] as $method => $field) {
            $path = $this->tmpDir . '/' . $method . '.php';
            file_put_contents($path, $compiler->export(entries: [$entry, ['method' => $method] + $entry]));
            try {
                EventRegistrar::boot(manifestPath: $path);
                self::fail('Expected rejection of ' . $method);
            } catch (InvalidArgumentException $error) {
                self::assertStringStartsWith('manifest[1].' . $field . ':', $error->getMessage());
            }
            self::assertSame([], EventManager::getInstance()->handlers);
        }

        $path = $this->tmpDir . '/valid.php';
        file_put_contents($path, $compiler->export(entries: [$entry]));
        self::assertSame(1, EventRegistrar::boot(manifestPath: $path)->registeredCount());
        self::assertSame(['go'], EventManager::getInstance()->dispatch(module: 'main', event: 'OnMagic'));
    }

    public function testD7ResultsFollowCoreConversion(): void
    {
        foreach ([null, new SpyLogger()] as $logger) {
            foreach ([true, false] as $compatible) {
                EventManager::reset();
                $original = new EventResult(type: EventResult::SUCCESS);
                $values = [false, null, 0, '', [], ['seen' => true], 'text', $original];
                $definitions = [];
                foreach ($values as $sort => $value) {
                    $definitions[] = [
                        'module' => 'main',
                        'event' => 'OnResult',
                        'callback' => static fn (): mixed => $value,
                        'sort' => $sort,
                        'compatible' => $compatible,
                    ];
                }
                EventRegistrar::boot(manifestPath: '', extraDefinitions: $definitions, logger: $logger);

                $event = new Event(moduleId: 'main', type: 'OnResult');
                EventManager::getInstance()->send(event: $event);
                $results = $event->getResults();
                self::assertSame([EventResult::UNDEFINED, EventResult::UNDEFINED, EventResult::SUCCESS], array_map(static fn (EventResult $r): int => $r->getType(), $results));
                self::assertSame(['seen' => true], $results[0]->getParameters());
                self::assertSame('text', $results[1]->getParameters());
                self::assertSame($original, $results[2]);
            }
        }
    }

    public function testOnlyLocalPhpFilesAreLoaded(): void
    {
        TempDir::write(path: $this->tmpDir . '/events.txt', contents: '<?php return [];');
        foreach (['php://filter/resource=' . $this->tmpDir . '/events.php', 'data:text/plain,x', $this->tmpDir . "/a\0.php", $this->tmpDir . '/events.txt', $this->tmpDir] as $path) {
            try {
                TrustedFile::load(path: $path);
                self::fail('Expected rejection');
            } catch (RuntimeException) {
                self::addToAssertionCount(1);
            }
        }

        try {
            EventRegistrar::boot(manifestPath: $this->tmpDir . '/events.txt');
            self::fail('Expected rejection');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('is not a readable local .php file', $error->getMessage());
            self::assertStringContainsString('--out=local/var/cache/events.php', $error->getMessage());
        }
    }
}
