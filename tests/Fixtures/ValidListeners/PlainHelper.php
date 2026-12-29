<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\ValidListeners;

final class PlainHelper
{
    public static function version(): string
    {
        return '1.0';
    }
}
