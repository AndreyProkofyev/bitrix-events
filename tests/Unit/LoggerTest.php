<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use Bitrix\Main\EventManager;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\EventContext;
use Proand\Bitrix\Events\EventRegistrar;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\SpyLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixEventManager.php';

final class LoggerTest extends TestCase
{
    private string $manifestPath;
    private string $tmpDir;

    protected function setUp(): void
    {
        EventManager::reset();
        $this->tmpDir = sys_get_temp_dir() . '/bitrix-events-log-' . bin2hex(random_bytes(4));
        mkdir($this->tmpDir, 0775, true);
        $this->manifestPath = $this->tmpDir . '/events.php';
        (new ManifestCompiler())->compileToFile(sourceDirs: [__DIR__ . '/../Fixtures/ValidListeners'], outputPath: $this->manifestPath);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
    }

    public function testNullLoggerIsUsedByDefault(): void
    {
        $prop = new \ReflectionProperty(class: EventRegistrar::class, property: 'log');
        self::assertInstanceOf(NullLogger::class, $prop->getValue(object: new EventRegistrar(manifestPath: $this->manifestPath))->logger);

        $compilerProp = new \ReflectionProperty(class: ManifestCompiler::class, property: 'log');
        self::assertInstanceOf(NullLogger::class, $compilerProp->getValue(object: new ManifestCompiler())->logger);
    }

    public function testRegisterLogsContextRegisteredAndSkippedCounts(): void
    {
        $spy = new SpyLogger();
        $registrar = EventRegistrar::boot(
            manifestPath: $this->manifestPath,
            contextDetector: static fn (): EventContext => EventContext::Public,
            logger: $spy,
        );
        $registrar->register();

        self::assertCount(1, $spy->records);
        self::assertSame('debug', $spy->records[0]['level']);
        self::assertSame('public', $spy->records[0]['context']['context']);
        self::assertSame($registrar->registeredCount(), $spy->records[0]['context']['registered']);
        self::assertSame(2, $spy->records[0]['context']['registered']);
        self::assertSame(3, $spy->records[0]['context']['skipped']);
    }

    public function testListenerFailureIsLoggedWithoutEventArguments(): void
    {
        $spy = new SpyLogger();
        EventRegistrar::boot(
            manifestPath: '',
            extraDefinitions: [
                [
                    'module' => 'main',
                    'event' => 'OnProlog',
                    'callback' => static function (mixed $payload): void {
                        throw new RuntimeException(message: 'boom');
                    },
                    'contexts' => [EventContext::Public],
                ],
            ],
            contextDetector: static fn (): EventContext => EventContext::Public,
            logger: $spy,
        );

        try {
            EventManager::getInstance()->dispatch('main', 'OnProlog', 'SECRET-EVENT-ARGUMENT');
            self::fail('Expected RuntimeException without onError');
        } catch (RuntimeException $e) {
            self::assertSame('boom', $e->getMessage());
        }

        $errors = $spy->at(level: 'error');
        self::assertCount(1, $errors);
        self::assertSame('main', $errors[0]['context']['module']);
        self::assertSame('OnProlog', $errors[0]['context']['event']);
        self::assertSame(self::class, $errors[0]['context']['class']);
        self::assertNull($errors[0]['context']['method']);
        self::assertSame(RuntimeException::class, $errors[0]['context']['exception_class']);
        self::assertArrayNotHasKey('exception', $errors[0]['context']);
        self::assertStringNotContainsString('SECRET-EVENT-ARGUMENT', $spy->dump());
    }

    public function testLazyListenerFailureIsLoggedAndOnErrorStillCalled(): void
    {
        $spy = new SpyLogger();
        $caught = [];
        EventRegistrar::boot(
            manifestPath: $this->manifestPath,
            serviceResolver: static fn (string $class): object => throw new RuntimeException(message: 'cannot build ' . $class),
            contextDetector: static fn (): EventContext => EventContext::Cli,
            onError: static function (Throwable $e, string $module, string $event) use (&$caught): void {
                $caught[] = $module . ':' . $event;
            },
            logger: $spy,
        );

        EventManager::getInstance()->dispatch('iblock', 'OnAfterIBlockElementUpdate', 'SECRET-ITEM');

        self::assertSame(['iblock:OnAfterIBlockElementUpdate'], $caught);
        $errors = $spy->at(level: 'error');
        self::assertCount(1, $errors);
        self::assertSame('iblock', $errors[0]['context']['module']);
        self::assertStringEndsWith('LazyAuditListener', (string) $errors[0]['context']['class']);
        self::assertNotNull($errors[0]['context']['method']);
        self::assertStringNotContainsString('SECRET-ITEM', $spy->dump());
    }

    public function testLoggerKeepsByReferenceArgumentsWorking(): void
    {
        $spy = new SpyLogger();
        EventRegistrar::boot(
            manifestPath: $this->manifestPath,
            contextDetector: static fn (): EventContext => EventContext::Admin,
            logger: $spy,
        );

        $menu = [['TEXT' => 'Edit']];
        EventManager::getInstance()->dispatchByRef(module: 'main', event: 'OnAdminContextMenuShow', refArg: $menu);

        self::assertCount(2, $menu);
        self::assertSame('Preview', $menu[1]['TEXT']);
        self::assertSame([], $spy->at(level: 'error'));
    }

    public function testCompilerLogsInfoSummary(): void
    {
        $spy = new SpyLogger();
        $out = $this->tmpDir . '/compiled.php';
        $src = __DIR__ . '/../Fixtures/ValidListeners';
        $entries = (new ManifestCompiler(logger: $spy))->compileToFile(sourceDirs: [$src], outputPath: $out);

        self::assertSame(['info'], $spy->levels());
        self::assertSame([
            'listeners_count' => count($entries),
            'output_path' => $out,
            'source_dirs' => [$src],
        ], $spy->records[0]['context']);
    }
}

