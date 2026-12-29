<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\ValidListeners;

use Bitrix\Main\Event;
use Bitrix\Main\EventResult;
use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;

final class ShopListeners
{
    /** @var list<string> */
    public static array $log = [];

    public static ?Event $lastEvent = null;

    public static ?EventResult $lastResult = null;

    /**
     * @param array<int, array<string, string>> $items
     */
    #[AsEventListener(
        module: 'main',
        event: 'OnAdminContextMenuShow',
        contexts: [EventContext::Admin],
    )]
    public static function addPreviewButton(array &$items): void
    {
        $items[] = ['TEXT' => 'Preview'];
        self::$log[] = 'admin.menu';
    }

    #[AsEventListener(
        module: 'main',
        event: 'OnUserLogin',
        contexts: [EventContext::Public],
        sort: 1000,
    )]
    public static function mergeWishlist(int $userId): void
    {
        self::$log[] = 'public.login:' . $userId;
    }

    #[AsEventListener(
        module: 'sale',
        event: 'OnSaleOrderSaved',
        contexts: [EventContext::Public, EventContext::Admin],
        sort: 50,
        compatible: false,
    )]
    public static function onOrderSaved(Event $event): EventResult
    {
        self::$lastEvent = $event;
        self::$log[] = 'order.saved:' . $event->getParameter(key: 'order');

        return self::$lastResult = new EventResult(type: EventResult::SUCCESS);
    }
}
