<?php

declare(strict_types=1);

use Bitrix\Main\EventManager;
use Proand\Bitrix\Events\EventContext;
use Proand\Bitrix\Events\EventRegistrar;

require dirname(__DIR__, 3) . '/vendor/autoload.php';
require dirname(__DIR__) . '/BitrixEventManager.php';

$classes = $argv[1];
$manifest = $argv[2];

$loaded = [];
spl_autoload_register(static function (string $class) use ($classes, &$loaded): void {
    if (!str_starts_with($class, 'App\\')) {
        return;
    }
    $loaded[] = $class;
    require $classes . '/' . substr($class, 4) . '.php';
});

$resolved = [];
$container = [
    'App\\Existing' => static fn (): object => new App\Existing(),
    'App\\Audit' => static fn (): object => new App\Audit(channel: 'audit'),
    'App\\Invalidator' => static fn (): object => new App\Invalidator(),
];
$get = static function (string $id) use (&$resolved, $container): object {
    return $resolved[$id] ??= $container[$id]();
};

$existing = $get('App\\Existing');
$invalidator = $get('App\\Invalidator');
$resolverCalls = 0;
$registrar = new EventRegistrar(
    manifestPath: $manifest,
    extraDefinitions: $invalidator instanceof App\Invalidator ? $invalidator->eventDefinitions() : [],
    serviceResolver: static function (string $class) use ($get, &$resolverCalls): object {
        $resolverCalls++;

        return $get($class);
    },
    contextDetector: static fn (): EventContext => EventContext::Admin,
);
$count = $registrar->register();
$afterRegister = ['loaded' => $loaded, 'audits' => App\Audit::$created, 'resolver' => $resolverCalls];

$events = EventManager::getInstance();
$events->dispatch('iblock', 'OnAfterIBlockElementUpdate', 'one');
$events->dispatch('iblock', 'OnAfterIBlockElementDelete', 'two');

echo json_encode([
    'count' => $count,
    'afterRegister' => $afterRegister,
    'audits' => App\Audit::$created,
    'resolver' => $resolverCalls,
    'handled' => App\Audit::$handled,
    'services' => array_keys($resolved),
    'invalidated' => $invalidator instanceof App\Invalidator ? $invalidator->calls : 0,
    'existing' => $existing::class,
], JSON_THROW_ON_ERROR);
