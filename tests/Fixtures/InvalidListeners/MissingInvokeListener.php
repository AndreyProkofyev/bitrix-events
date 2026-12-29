<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\InvalidListeners;

use Proand\Bitrix\Events\AsEventListener;

#[AsEventListener(module: 'main', event: 'OnProlog')]
final class MissingInvokeListener
{
}
