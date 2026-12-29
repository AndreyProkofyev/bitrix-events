<?php

declare(strict_types=1);

use Proand\Bitrix\Events\EventContext;
use Proand\Bitrix\Events\EventRegistrar;
use Shop\Support\DemoEvents;
use Shop\Support\DemoServices;

$root = dirname(__DIR__, 3) . '/examples/storefront';
require dirname(__DIR__, 3) . '/vendor/autoload.php';
require $root . '/support/bitrix.php';
require $root . '/support/services.php';

$counts = [];
foreach (EventContext::all() as $context) {
    DemoEvents::reset();
    DemoServices::configure(manifestPath: $argv[1], context: $context, cacheInvalidationDefinitions: [[
        'module' => 'iblock',
        'event' => 'OnAfterIBlockElementUpdate',
        'callback' => static function (array $fields): void {},
        'contexts' => ['admin', 'cli'],
    ]]);
    require $root . '/local/php_interface/init.php';
    $counts[] = DemoServices::get(id: EventRegistrar::class)->registeredCount();
}
echo implode(' ', $counts);
