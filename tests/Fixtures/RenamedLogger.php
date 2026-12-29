<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures;

use Psr\Log\LoggerInterface;

# PSR-3 implementation with renamed parameters.
final readonly class RenamedLogger implements LoggerInterface
{
    public SpyLogger $spy;

    public function __construct()
    {
        $this->spy = new SpyLogger();
    }

    /** @param array<array-key, mixed> $data */
    public function log(mixed $severity, mixed $text, array $data = []): void
    {
        $this->spy->log($severity, $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function emergency(mixed $text, array $data = []): void
    {
        $this->log('emergency', $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function alert(mixed $text, array $data = []): void
    {
        $this->log('alert', $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function critical(mixed $text, array $data = []): void
    {
        $this->log('critical', $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function error(mixed $text, array $data = []): void
    {
        $this->log('error', $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function warning(mixed $text, array $data = []): void
    {
        $this->log('warning', $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function notice(mixed $text, array $data = []): void
    {
        $this->log('notice', $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function info(mixed $text, array $data = []): void
    {
        $this->log('info', $text, $data);
    }

    /** @param array<array-key, mixed> $data */
    public function debug(mixed $text, array $data = []): void
    {
        $this->log('debug', $text, $data);
    }
}
