<?php

declare(strict_types=1);

use Proand\Bitrix\Events\EventRegistrar;
use Shop\Support\DemoServices;

#region Регистрация подписок
DemoServices::get(id: EventRegistrar::class)->register();
#endregion Регистрация подписок
