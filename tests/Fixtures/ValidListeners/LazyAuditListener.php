<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\ValidListeners;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;

#[AsEventListener(
    module: 'iblock',
    event: 'OnAfterIBlockElementUpdate',
    contexts: [EventContext::Admin, EventContext::Cli],
    sort: 200,
)]
#[AsEventListener(
    module: 'iblock',
    event: 'OnAfterIBlockElementDelete',
    contexts: [EventContext::Admin, EventContext::Cli],
    sort: 200,
)]
final class LazyAuditListener
{
    public static int $constructedCount = 0;

    /** @var list<string> */
    public static array $handled = [];

    public function __construct(
        private readonly string $prefix = 'default',
    ) {
        self::$constructedCount++;
    }

    public function __invoke(string $payload): void
    {
        self::$handled[] = $this->prefix . ':' . $payload;
    }
}
