<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures;

use Psr\Log\AbstractLogger;

/**
 * In-memory PSR-3 logger for tests.
 */
final class SpyLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<array-key, mixed>}> */
    public array $records = [];

    /** @param array<array-key, mixed> $context */
    public function log(mixed $level, mixed $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }

    /**
     * @return list<string>
     */
    public function levels(): array
    {
        return array_map(static fn (array $r): string => $r['level'], $this->records);
    }

    /**
     * @return list<array{level: string, message: string, context: array<array-key, mixed>}>
     */
    public function at(string $level): array
    {
        return array_values(array_filter($this->records, static fn (array $r): bool => $r['level'] === $level));
    }

    /**
     * Serialized raw records, including whatever objects were passed in the context.
     */
    public function dump(): string
    {
        return serialize($this->records);
    }
}

