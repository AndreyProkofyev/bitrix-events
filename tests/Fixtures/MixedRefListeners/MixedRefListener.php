<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\MixedRefListeners;

use Proand\Bitrix\Events\AsEventListener;

final class MixedRefListener
{
    /**
     * @param list<int> $items
     */
    #[AsEventListener(module: 'main', event: 'OnStatic')]
    public static function onStatic(int $id, array &$items): bool
    {
        $items[] = $id;

        return false;
    }

    /**
     * @param list<int> $items
     */
    #[AsEventListener(module: 'main', event: 'OnInstance')]
    public function onInstance(int $id, array &$items): bool
    {
        $items[] = $id;

        return false;
    }
}
