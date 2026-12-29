<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\RefListeners;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;

/**
 * Non-static listener whose method receives the argument by reference.
 */
final class NonStaticRefListener
{
    public static int $calls = 0;

    /**
     * @param array<int, array<string, string>> $items
     */
    #[AsEventListener(
        module: 'main',
        event: 'OnAdminContextMenuShow',
        contexts: [EventContext::Admin],
    )]
    public function appendItem(array &$items): void
    {
        $items[] = ['TEXT' => 'From non-static listener'];
        self::$calls++;
    }
}
