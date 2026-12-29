<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures;

use LogicException;
use Psr\Log\AbstractLogger;

final class FailingLogger extends AbstractLogger
{
    /** @param array<array-key, mixed> $context */
    public function log(mixed $level, mixed $message, array $context = []): void
    {
        throw new LogicException(message: 'logger is down');
    }
}
