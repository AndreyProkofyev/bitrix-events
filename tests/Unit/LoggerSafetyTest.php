<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Unit;

use Bitrix\Main\EventManager;
use LogicException;
use PHPUnit\Framework\TestCase;
use Proand\Bitrix\Events\EventRegistrar;
use Proand\Bitrix\Events\ManifestCompiler;
use Proand\Bitrix\Events\Tests\Fixtures\CustomNullLogger;
use Proand\Bitrix\Events\Tests\Fixtures\FailingLogger;
use Proand\Bitrix\Events\Tests\Fixtures\RenamedLogger;
use Proand\Bitrix\Events\Tests\Fixtures\SpyLogger;
use Proand\Bitrix\Events\Tests\Fixtures\TempDir;
use Psr\Log\LoggerInterface;
use RuntimeException;
use Throwable;

require_once __DIR__ . '/../Fixtures/BitrixEventManager.php';

final class LoggerSafetyTest extends TestCase
{
    private string|false $ignoreArgs;
    private string|false $stringParamMaxLen;

    protected function setUp(): void
    {
        EventManager::reset();
        $this->ignoreArgs = ini_set('zend.exception_ignore_args', '0');
        $this->stringParamMaxLen = ini_get('zend.exception_string_param_max_len');
        ini_set('zend.exception_string_param_max_len', '15');
    }

    protected function tearDown(): void
    {
        if ($this->ignoreArgs !== false) {
            ini_set('zend.exception_ignore_args', $this->ignoreArgs);
        }
        if ($this->stringParamMaxLen !== false) {
            ini_set('zend.exception_string_param_max_len', $this->stringParamMaxLen);
        }
    }

    public function testOnlySafeMetadataIsLogged(): void
    {
        foreach ([true, false] as $withHandler) {
            EventManager::reset();
            $thrown = $this->secretFailure(argument: 'MARKER-STACK');
            self::assertStringContainsString('MARKER-STACK', $thrown->getTraceAsString());

            $spy = new SpyLogger();
            $handled = [];
            $this->subscribe(callback: static fn () => throw $thrown, logger: $spy, onError: $withHandler ? static function (Throwable $error) use (&$handled): void {
                $handled[] = $error;
            } : null);

            try {
                EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog');
                self::assertTrue($withHandler);
                self::assertSame([$thrown], $handled);
            } catch (RuntimeException $error) {
                self::assertFalse($withHandler);
                self::assertSame($thrown, $error);
            }

            $errors = $spy->at(level: 'error');
            self::assertCount(1, $errors);
            self::assertSame('RuntimeException', $errors[0]['context']['exception_class']);
            self::assertSame(42, $errors[0]['context']['exception_code']);
            foreach ($errors[0]['context'] as $value) {
                self::assertTrue(is_scalar($value) || $value === null);
            }
            self::assertStringNotContainsString('MARKER', $spy->dump());
        }
    }

    public function testRenamedParametersAndNullLoggerSubclass(): void
    {
        $renamed = new RenamedLogger();
        $dir = TempDir::create(prefix: 'renamed');
        try {
            (new ManifestCompiler(logger: $renamed))->compileToFile(sourceDirs: [__DIR__ . '/../Fixtures/ValidListeners'], outputPath: $dir . '/events.php');
        } finally {
            TempDir::remove(dir: $dir);
        }
        $this->subscribe(callback: static fn () => throw new RuntimeException(), logger: $renamed, onError: static function (): void {});
        EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog');
        self::assertSame(['info', 'debug', 'error'], $renamed->spy->levels());

        EventManager::reset();
        $custom = new CustomNullLogger();
        $this->subscribe(callback: static fn () => throw new RuntimeException(), logger: $custom, onError: static function (): void {});
        EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog');
        self::assertSame(['debug', 'error'], $custom->levels);
    }

    public function testSubclassIsObservedWithoutOnError(): void
    {
        $custom = new CustomNullLogger();
        $this->subscribe(callback: static fn () => throw new RuntimeException(), logger: $custom, onError: null);
        $this->expectException(RuntimeException::class);
        try {
            EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog');
        } finally {
            self::assertSame(['debug', 'error'], $custom->levels);
        }
    }

    public function testFailingLoggerKeepsTheOriginalError(): void
    {
        $thrown = new RuntimeException(message: 'listener', code: 7);
        $handled = [];
        $registrar = $this->subscribe(callback: static fn () => throw $thrown, logger: new FailingLogger(), onError: static function (Throwable $error) use (&$handled): void {
            $handled[] = $error;
        });
        self::assertTrue($registrar->isRegistered());
        self::assertSame([null], EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog'));
        self::assertSame([$thrown], $handled);

        EventManager::reset();
        $this->subscribe(callback: static fn () => throw $thrown, logger: new FailingLogger(), onError: null);
        try {
            EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog');
            self::fail('Expected original error');
        } catch (RuntimeException $error) {
            self::assertSame($thrown, $error);
        }
    }

    public function testFailingOnErrorDoesNotRepeatTheRecord(): void
    {
        $spy = new SpyLogger();
        $calls = 0;
        $this->subscribe(callback: static fn () => throw new RuntimeException(), logger: $spy, onError: static function () use (&$calls): never {
            $calls++;
            throw new LogicException();
        });
        try {
            EventManager::getInstance()->dispatch(module: 'main', event: 'OnProlog');
            self::fail('Expected LogicException');
        } catch (LogicException) {
        }
        self::assertSame(1, $calls);
        self::assertCount(1, $spy->at(level: 'error'));
    }

    public function testCompilerWarnings(): void
    {
        $dir = TempDir::create(prefix: 'warn');
        try {
            mkdir($dir . '/src');
            $spy = new SpyLogger();
            $compiler = new ManifestCompiler(logger: $spy);
            $compiler->compileToFile(sourceDirs: [$dir . '/src'], outputPath: $dir . '/events.php');
            self::assertFalse($compiler->isUpToDate(sourceDirs: [$dir . '/src'], manifestPath: $dir . '/missing.php'));
            self::assertSame(['warning', 'info', 'warning'], $spy->levels());
        } finally {
            TempDir::remove(dir: $dir);
        }
    }

    private function subscribe(callable $callback, LoggerInterface $logger, ?\Closure $onError): EventRegistrar
    {
        return EventRegistrar::boot(
            manifestPath: '',
            extraDefinitions: [['module' => 'main', 'event' => 'OnProlog', 'callback' => $callback]],
            onError: $onError,
            logger: $logger,
        );
    }

    private function secretFailure(string $argument): RuntimeException
    {
        return new RuntimeException(message: 'MARKER-MESSAGE', code: 42, previous: new LogicException(message: 'MARKER-PREVIOUS'));
    }
}
