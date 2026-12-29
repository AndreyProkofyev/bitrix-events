<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Internal;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Throwable;

/**
 * The single place that talks to PSR-3 implementations (psr/log 1.1, 2.x and 3.x).
 *
 * Implementations may rename parameters or extend NullLogger, so calls are positional
 * and only the exact NullLogger class counts as disabled. A failing logger never
 * replaces the outcome of registration, compilation or a listener call.
 *
 * @internal
 */
final readonly class LoggerAdapter
{
    private function __construct(
        public LoggerInterface $logger,
        public bool $enabled,
    ) {}

    public static function create(?LoggerInterface $logger): self
    {
        $logger ??= new NullLogger();

        return new self(logger: $logger, enabled: $logger::class !== NullLogger::class);
    }

    /**
     * @param array<string, mixed> $context
     */
    public function log(string $level, string $message, array $context): void
    {
        if (!$this->enabled) {
            return;
        }

        try {
            $this->logger->log($level, $message, $context);
        } catch (Throwable) {
            # The observer failed; the caller keeps its own result or original error.
        }
    }
}
