<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\InvalidListeners;

use Proand\Bitrix\Events\AsEventListener;

final class PrivateMethodListener
{
    #[AsEventListener(module: 'main', event: 'OnProlog')]
    private static function hidden(): void
    {
    }
}
