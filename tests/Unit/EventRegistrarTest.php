<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use Bitrix\Main\Event;
use Bitrix\Main\EventManager;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\EventContext;
use Proand\Bitrix\Events\EventRegistrar;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\RefListeners\NonStaticRefListener;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\LazyAuditListener;
use Proand\Bitrix\Events\Tests\Fixtures\ValidListeners\ShopListeners;
use InvalidArgumentException;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixEventManager.php';

final class EventRegistrarTest extends TestCase
{
    private string $manifestPath;

    protected function setUp(): void
    {
        EventManager::reset();
        ShopListeners::$log = [];
        LazyAuditListener::$constructedCount = 0;
        LazyAuditListener::$handled = [];

        $this->manifestPath = sys_get_temp_dir() . '/bitrix-events-reg-' . bin2hex(random_bytes(4)) . '.php';
        (new ManifestCompiler())->compileToFile(sourceDirs: [__DIR__ . '/../Fixtures/ValidListeners'], outputPath: $this->manifestPath);
    }

    protected function tearDown(): void
    {
        @unlink($this->manifestPath);
    }

    public function testPublicContextSkipsAdminAndCliListeners(): void
    {
        $registrar = EventRegistrar::boot(
            manifestPath: $this->manifestPath,
            contextDetector: static fn (): EventContext => EventContext::Public,
        );

        self::assertTrue($registrar->isRegistered());
        self::assertSame(2, $registrar->registeredCount());

        $events = EventManager::getInstance();
        self::assertCount(2, $events->handlers);
        self::assertSame('OnSaleOrderSaved', $events->handlers[0]['event']);
        self::assertFalse($events->handlers[0]['compatible']);
        self::assertSame('OnUserLogin', $events->handlers[1]['event']);
        self::assertTrue($events->handlers[1]['compatible']);
        self::assertSame(1000, $events->handlers[1]['sort']);

        $events->dispatch('main', 'OnUserLogin', 42);
        $orderSaved = new Event(moduleId: 'sale', type: 'OnSaleOrderSaved', parameters: ['order' => 'ORD-7']);
        $events->send(event: $orderSaved);
        self::assertSame($orderSaved, ShopListeners::$lastEvent);
        self::assertSame([ShopListeners::$lastResult], $orderSaved->getResults());
        self::assertSame(['public.login:42', 'order.saved:ORD-7'], ShopListeners::$log);
        self::assertSame(0, LazyAuditListener::$constructedCount);
    }

    public function testAdminContextRegistersAdminListenersAndPreservesByRef(): void
    {
        $registrar = EventRegistrar::boot(
            manifestPath: $this->manifestPath,
            serviceResolver: static fn (string $class): object => new LazyAuditListener(prefix: 'resolved'),
            contextDetector: static fn (): EventContext => EventContext::Admin,
        );

        # Admin gets: OnSaleOrderSaved (public+admin), OnAdminContextMenuShow (admin), 2x LazyAuditListener (admin+cli).
        self::assertSame(4, $registrar->registeredCount());
        # Lazy service MUST NOT be instantiated during boot/register!
        self::assertSame(0, LazyAuditListener::$constructedCount);

        $events = EventManager::getInstance();
        $menu = [['TEXT' => 'Edit']];
        $events->dispatchByRef(module: 'main', event: 'OnAdminContextMenuShow', refArg: $menu);

        self::assertCount(2, $menu);
        self::assertSame('Preview', $menu[1]['TEXT']);
        self::assertSame(0, LazyAuditListener::$constructedCount);

        # Now fire iblock event — service is instantiated once and reused across events.
        $events->dispatch('iblock', 'OnAfterIBlockElementUpdate', 'item-1');
        $events->dispatch('iblock', 'OnAfterIBlockElementDelete', 'item-2');

        self::assertSame(1, LazyAuditListener::$constructedCount);
        self::assertSame(['resolved:item-1', 'resolved:item-2'], LazyAuditListener::$handled);
    }

    public function testCliContextRegistersOnlyCliListeners(): void
    {
        $registrar = EventRegistrar::boot(
            manifestPath: $this->manifestPath,
            contextDetector: static fn (): EventContext => EventContext::Cli,
        );

        self::assertSame(2, $registrar->registeredCount());
        self::assertSame(0, LazyAuditListener::$constructedCount);

        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', 'cli-item');
        self::assertSame(1, LazyAuditListener::$constructedCount);
        self::assertSame(['default:cli-item'], LazyAuditListener::$handled);
    }

    public function testExtraDefinitionsIntegrateSoftlyWithBitrixCacheStyleEntries(): void
    {
        $invalidated = [];

        $extra = [
            [
                'module' => 'iblock',
                'event' => 'OnAfterIBlockElementUpdate',
                'callback' => static function (array $fields) use (&$invalidated): void {
                    $invalidated[] = $fields['IBLOCK_CODE'] ?? 'unknown';
                },
                'sort' => 100,
                'compatible' => true,
                'contexts' => ['admin', 'cli'],
            ],
            [
                'module' => 'main',
                'event' => 'OnAfterClearCache',
                'callback' => static function () use (&$invalidated): void {
                    $invalidated[] = 'all';
                },
                'sort' => 100,
                'compatible' => true,
                'contexts' => ['public', 'admin', 'cli'],
            ],
        ];

        # On public hit: only OnAfterClearCache from extraDefinitions is registered.
        $publicRegistrar = EventRegistrar::boot(
            manifestPath: '',
            extraDefinitions: $extra,
            contextDetector: static fn (): EventContext => EventContext::Public,
        );
        self::assertSame(1, $publicRegistrar->registeredCount());

        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_CODE' => 'catalog']);
        self::assertSame([], $invalidated);

        EventManager::getInstance()->dispatch(module: 'main', event: 'OnAfterClearCache');
        self::assertSame(['all'], $invalidated);

        # On admin hit: both extra definitions are registered.
        EventManager::reset();
        $adminRegistrar = EventRegistrar::boot(
            manifestPath: '',
            extraDefinitions: $extra,
            contextDetector: static fn (): EventContext => EventContext::Admin,
        );
        self::assertSame(2, $adminRegistrar->registeredCount());

        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', ['IBLOCK_CODE' => 'catalog']);
        self::assertSame(['all', 'catalog'], $invalidated);
    }

    public function testRegisterIsIdempotent(): void
    {
        $registrar = new EventRegistrar(
            manifestPath: $this->manifestPath,
            contextDetector: static fn (): EventContext => EventContext::Public,
        );

        self::assertSame(2, $registrar->register());
        self::assertSame(2, $registrar->register());
        self::assertCount(2, EventManager::getInstance()->handlers);
    }

    public function testOnErrorCatchesListenerExceptions(): void
    {
        $caught = [];

        EventRegistrar::boot(
            manifestPath: '',
            extraDefinitions: [
                [
                    'module' => 'main',
                    'event' => 'OnProlog',
                    'callback' => static function (): void {
                        throw new RuntimeException(message: 'boom');
                    },
                    'contexts' => [EventContext::Public],
                ],
            ],
            contextDetector: static fn (): EventContext => EventContext::Public,
            onError: static function (Throwable $e, string $module, string $event) use (&$caught): void {
                $caught[] = sprintf('%s:%s:%s', $module, $event, $e->getMessage());
            },
        );

        EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog');
        self::assertSame(['main:OnProlog:boom'], $caught);
    }

    public function testMissingManifestThrowsHelpfulRuntimeException(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('bitrix-events compile');

        EventRegistrar::boot(
            manifestPath: '/tmp/nonexistent-bitrix-events-manifest-' . bin2hex(random_bytes(4)) . '.php',
        );
    }

    public function testNonStaticListenerKeepsByReferenceArguments(): void
    {
        $manifestPath = sys_get_temp_dir() . '/bitrix-events-ref-' . bin2hex(random_bytes(4)) . '.php';
        (new ManifestCompiler())->compileToFile(sourceDirs: [__DIR__ . '/../Fixtures/RefListeners'], outputPath: $manifestPath);

        try {
            foreach ([null, new \Proand\Bitrix\Events\Tests\Fixtures\SpyLogger()] as $logger) {
                EventManager::reset();
                NonStaticRefListener::$calls = 0;

                $registrar = EventRegistrar::boot(
                    manifestPath: $manifestPath,
                    contextDetector: static fn (): EventContext => EventContext::Admin,
                    logger: $logger,
                );
                self::assertSame(1, $registrar->registeredCount());

                $items = [['TEXT' => 'Edit']];
                EventManager::getInstance()->dispatchByRef(module: 'main', event: 'OnAdminContextMenuShow', refArg: $items);

                self::assertCount(2, $items);
                self::assertSame('From non-static listener', $items[1]['TEXT']);
                self::assertSame(1, NonStaticRefListener::$calls);
            }
        } finally {
            @unlink($manifestPath);
        }
    }

    public function testMalformedExtraDefinitionThrowsInvalidArgumentException(): void
    {
        $cases = [
            'missing module' => ['event' => 'OnProlog', 'callback' => static function (): void {}],
            'non-string event' => ['module' => 'main', 'event' => 42, 'callback' => static function (): void {}],
            'non-int sort' => ['module' => 'main', 'event' => 'OnProlog', 'sort' => '100', 'callback' => static function (): void {}],
            'non-bool compatible' => ['module' => 'main', 'event' => 'OnProlog', 'compatible' => 'yes', 'callback' => static function (): void {}],
            'non-list contexts' => ['module' => 'main', 'event' => 'OnProlog', 'contexts' => 'admin', 'callback' => static function (): void {}],
            'not an array' => 'broken',
        ];

        foreach ($cases as $label => $definition) {
            EventManager::reset();
            try {
                EventRegistrar::boot(
                    manifestPath: '',
                    extraDefinitions: [$definition],
                    contextDetector: static fn (): EventContext => EventContext::Public,
                );
                self::fail('Expected InvalidArgumentException: ' . $label);
            } catch (InvalidArgumentException $e) {
                self::assertNotSame('', $e->getMessage(), $label);
            }
            self::assertSame([], EventManager::getInstance()->handlers, $label);
        }
    }
}
