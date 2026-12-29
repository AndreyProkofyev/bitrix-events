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
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\SpyLogger;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\LazyAuditListener;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\ShopListeners;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixEventManager.php';

final class RegistrationSafetyTest extends TestCase
{
    private string $tmpDir;

    protected function setUp(): void
    {
        EventManager::reset();
        ShopListeners::$log = [];
        $this->tmpDir = TempDir::create(prefix: 'safety');
    }

    protected function tearDown(): void
    {
        TempDir::remove(dir: $this->tmpDir);
    }

    public function testInvalidDefinitionLeavesNoPartialSubscriptions(): void
    {
        $events = EventManager::getInstance();
        $events->addEventHandler(fromModuleId: 'main', eventType: 'OnForeign', callback: static fn (): null => null);
        $before = $events->handlers;

        $registrar = new EventRegistrar(
            manifestPath: '',
            extraDefinitions: [
                ['module' => 'main', 'event' => 'OnProlog', 'callback' => static fn (): null => null],
                ['module' => 'main', 'event' => 'OnEpilog', 'callback' => 'missing_function_for_test'],
            ],
        );
        foreach ([1, 2] as $attempt) {
            try {
                $registrar->register();
                self::fail('Expected InvalidArgumentException on attempt ' . $attempt);
            } catch (InvalidArgumentException $error) {
                self::assertStringContainsString('extraDefinitions[1].callback', $error->getMessage());
            }
            self::assertSame($before, $events->handlers);
            self::assertFalse($registrar->isRegistered());
            self::assertSame(0, $registrar->registeredCount());
        }
    }

    public function testManagerFailureRollsBackOwnHandlers(): void
    {
        $events = EventManager::getInstance();
        $definitions = [
            ['module' => 'main', 'event' => 'OnProlog', 'callback' => static fn (): null => null],
            ['module' => 'main', 'event' => 'OnEpilog', 'callback' => static fn (): null => null, 'compatible' => false],
            ['module' => 'sale', 'event' => 'OnSaleOrderSaved', 'callback' => static fn (): null => null, 'compatible' => false],
        ];
        $logger = new SpyLogger();
        $registrar = new EventRegistrar(manifestPath: '', extraDefinitions: $definitions, logger: $logger);

        $events->failOnAdd = 2;
        try {
            $registrar->register();
            self::fail('Expected manager failure');
        } catch (RuntimeException $error) {
            self::assertSame('Event manager refused the handler', $error->getMessage());
        }
        self::assertSame([], $events->handlers);
        self::assertSame(['warning'], $logger->levels());

        $foreign = $events->addEventHandler(fromModuleId: 'main', eventType: 'OnEpilog', callback: static fn (): null => null);
        $events->failOnAdd = 6;
        try {
            $registrar->register();
            self::fail('Expected manager failure');
        } catch (RuntimeException) {
        }
        self::assertSame([$foreign], array_keys($events->handlers));
        self::assertFalse($registrar->isRegistered());

        self::assertSame(3, $registrar->register());
        self::assertCount(4, $events->handlers);
    }

    public function testStrictExtraDefinitionsInEveryContext(): void
    {
        $ok = ['module' => 'main', 'event' => 'OnProlog', 'callback' => static fn (): null => null];
        $cases = [
            'contexts' => [
                ['contexts' => []] + $ok,
                ['contexts' => null] + $ok,
                ['contexts' => ['a' => 'admin']] + $ok,
                ['contexts' => [['admin']]] + $ok,
                ['contexts' => ['web']] + $ok,
                ['contexts' => [1]] + $ok,
            ],
            'module' => [['module' => ' '] + $ok, ['module' => null] + $ok],
            'sort' => [['sort' => null] + $ok],
            'callback' => [
                ['callback' => 42] + $ok,
                ['class' => ShopListeners::class, 'method' => 'mergeWishlist'] + $ok,
                ['module' => 'main', 'event' => 'OnProlog'],
            ],
            'method' => [['module' => 'main', 'event' => 'OnProlog', 'class' => ShopListeners::class]],
            'static' => [['module' => 'main', 'event' => 'OnProlog', 'class' => ShopListeners::class, 'method' => 'mergeWishlist', 'static' => 'false']],
            'unknown' => [['unknown' => true] + $ok],
        ];

        foreach (EventContext::all() as $context) {
            foreach ($cases as $field => $definitions) {
                foreach ($definitions as $definition) {
                    $this->assertRejected(field: 'extraDefinitions[1].' . $field, definition: $definition, context: $context);
                }
            }
        }

        $this->assertRejected(
            field: 'extraDefinitions[1].sort',
            definition: ['contexts' => ['cli'], 'sort' => '1'] + $ok,
            context: EventContext::Public,
        );
    }

    public function testActiveMethodTargetsAreChecked(): void
    {
        $base = ['module' => 'main', 'event' => 'OnProlog'];
        $cases = [
            ['class', $base + ['class' => 'Missing\\Listener', 'method' => 'run']],
            ['method', $base + ['class' => LazyAuditListener::class, 'method' => 'missing']],
            ['method', $base + ['class' => LazyAuditListener::class, 'method' => '__construct']],
            ['static', $base + ['class' => ShopListeners::class, 'method' => 'mergeWishlist', 'static' => false]],
        ];
        foreach ($cases as [$field, $definition]) {
            $this->assertRejected(field: 'extraDefinitions[1].' . $field, definition: $definition, context: EventContext::Admin);
        }

        EventRegistrar::boot(
            manifestPath: '',
            extraDefinitions: [$base + ['class' => ShopListeners::class, 'method' => 'mergeWishlist']],
        );
        EventManager::getInstance()->dispatch('main', 'OnProlog', 5);
        self::assertSame(['public.login:5'], ShopListeners::$log);
    }

    public function testStrictManifestSchema(): void
    {
        $compiler = new ManifestCompiler();
        $entries = $compiler->compile(sourceDirs: [__DIR__ . '/../Fixtures/ValidListeners']);
        $entries = array_map(static function (array $entry): array {
            unset($entry['parameters']);
            $entry['references'] = '';

            return $entry;
        }, $entries);
        $valid = ['schema' => 2, 'listeners' => $entries];

        $missing = $valid;
        unset($missing['listeners'][0]['references']);
        $badStatic = $valid;
        $badStatic['listeners'][0]['static'] = 'false';
        $noContexts = $valid;
        $noContexts['listeners'][0]['contexts'] = [];
        $badRefs = $valid;
        $badRefs['listeners'][0]['references'] = 'x';
        $gone = $valid;
        $gone['listeners'][] = ['class' => LazyAuditListener::class, 'method' => 'removed', 'static' => false, 'contexts' => ['public', 'admin', 'cli']] + $entries[0];

        $cases = [
            'manifest: unsupported format' => $entries,
            'manifest: unsupported format, schema 2' => ['schema' => 1, 'listeners' => $entries],
            'manifest[0].references' => $missing,
            'manifest[0].static' => $badStatic,
            'manifest[0].contexts' => $noContexts,
            'manifest[5].method' => $gone,
        ];
        foreach ([...array_map(null, array_keys($cases), array_values($cases)), ['manifest[0].references', $badRefs]] as [$expected, $data]) {
            $path = $this->tmpDir . '/' . bin2hex(random_bytes(4)) . '.php';
            file_put_contents($path, '<?php return ' . var_export($data, true) . ';');
            foreach (EventContext::all() as $context) {
                try {
                    EventRegistrar::boot(manifestPath: $path, contextDetector: static fn (): EventContext => $context);
                    self::fail('Expected rejection: ' . $expected);
                } catch (InvalidArgumentException $error) {
                    self::assertStringContainsString($expected, $error->getMessage());
                    self::assertStringContainsString('--src=local/classes --out=', $error->getMessage());
                }
                self::assertSame([], EventManager::getInstance()->handlers);
            }
        }
    }

    public function testD7AndLegacyDispatchWithAndWithoutWrappers(): void
    {
        $path = $this->tmpDir . '/events.php';
        (new ManifestCompiler())->compileToFile(sourceDirs: [__DIR__ . '/../Fixtures/ValidListeners'], outputPath: $path);

        foreach ([null, new SpyLogger()] as $logger) {
            EventManager::reset();
            $got = [];
            EventRegistrar::boot(
                manifestPath: $path,
                extraDefinitions: [
                    ['module' => 'sale', 'event' => 'OnSaleOrderSaved', 'callback' => static function (string $order, int $count) use (&$got): array {
                        $got = [$order, $count];

                        return ['seen' => true];
                    }, 'sort' => 10],
                    ['module' => 'main', 'event' => 'OnBeforeSomething', 'callback' => static function (int $id, array &$fields): bool {
                        $fields['ID'] = $id;

                        return false;
                    }],
                ],
                contextDetector: static fn (): EventContext => EventContext::Public,
                logger: $logger,
            );
            $events = EventManager::getInstance();

            $event = new Event(moduleId: 'sale', type: 'OnSaleOrderSaved', parameters: ['order' => 'ORD-1', 'count' => 2]);
            $events->send(event: $event);
            self::assertSame(['ORD-1', 2], $got);
            self::assertSame($event, ShopListeners::$lastEvent);
            $results = $event->getResults();
            self::assertCount(2, $results);
            self::assertSame(EventResult::UNDEFINED, $results[0]->getType());
            self::assertSame(['seen' => true], $results[0]->getParameters());
            self::assertSame(EventResult::SUCCESS, $results[1]->getType());
            self::assertSame(ShopListeners::$lastResult, $results[1]);

            $fields = [];
            self::assertSame([false], $events->executeModuleEventEx(module: 'main', event: 'OnBeforeSomething', args: [3, &$fields]));
            self::assertSame(['ID' => 3], $fields);
        }
    }

    public function testSortOrderOnOneEvent(): void
    {
        $order = [];
        $handler = static function (string $label) use (&$order): \Closure {
            return static function () use (&$order, $label): void {
                $order[] = $label;
            };
        };
        EventRegistrar::boot(manifestPath: '', extraDefinitions: [
            ['module' => 'main', 'event' => 'OnUserLogin', 'callback' => $handler('late'), 'sort' => 1000],
            ['module' => 'main', 'event' => 'OnUserLogin', 'callback' => $handler('early'), 'sort' => 100],
        ]);
        EventManager::getInstance()->dispatch('main', 'OnUserLogin', 7, []);
        self::assertSame(['early', 'late'], $order);
    }

    public function testMissingManifestHintIsACompleteCommand(): void
    {
        $path = $this->tmpDir . '/none.php';
        try {
            EventRegistrar::boot(manifestPath: $path);
            self::fail('Expected RuntimeException');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('vendor/bin/bitrix-events compile --src=local/classes --out=' . $path, $error->getMessage());
        }
    }

    /**
     * @param array<string, mixed> $definition
     */
    private function assertRejected(string $field, array $definition, EventContext $context): void
    {
        EventManager::reset();
        try {
            (new EventRegistrar(
                manifestPath: '',
                extraDefinitions: [['module' => 'main', 'event' => 'OnFirst', 'callback' => static fn (): null => null], $definition],
                contextDetector: static fn (): EventContext => $context,
            ))->register();
            self::fail('Expected rejection: ' . $field);
        } catch (InvalidArgumentException $error) {
            self::assertStringStartsWith($field . ':', $error->getMessage());
        } catch (Throwable $error) {
            self::fail($field . ': unexpected ' . $error::class);
        }
        self::assertSame([], EventManager::getInstance()->handlers);
    }
}
