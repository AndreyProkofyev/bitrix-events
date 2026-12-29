<?php

declare(strict_types=1);

require_once __DIR__ . '/../../vendor/autoload.php';
require_once __DIR__ . '/support/bitrix.php';
require_once __DIR__ . '/support/services.php';

use Bitrix\Main\EventManager;
use Proand\Bitrix\Events\EventContext;
use Proand\Bitrix\Events\EventRegistrar;
use Shop\Admin\AdminPage;
use Shop\Catalog\PriceAuditService;
use Shop\Catalog\WishlistSync;
use Shop\Support\DemoEvents;
use Shop\Support\DemoServices;
use Shop\Support\IblockCodes;

$root = __DIR__ . '/../..';
$srcDir = __DIR__ . '/local/classes';
$manifestPath = __DIR__ . '/local/var/cache/events.php';

#region 1. Сборка манифеста отдельным процессом
$compile = static function (string $extra = '') use ($root, $srcDir, $manifestPath): array {
    exec(sprintf(
        '%s %s compile --src=%s --out=%s %s 2>&1',
        escapeshellarg(PHP_BINARY),
        escapeshellarg($root . '/bin/bitrix-events'),
        escapeshellarg($srcDir),
        escapeshellarg($manifestPath),
        $extra,
    ), $output, $code);

    return [$code, implode("\n", $output)];
};
[$code, $output] = $compile();
DemoEvents::expectSame(expected: 0, actual: $code, label: $output);
DemoEvents::expectSame(expected: true, actual: str_starts_with($output, 'Compiled 4 listener(s)'), label: 'compiled listener count');
DemoEvents::expectSame(expected: 0, actual: $compile('--check')[0], label: 'manifest is up to date');
echo "[compile] Собрано слушателей: 4 -> local/var/cache/events.php\n";
#endregion 1. Сборка манифеста отдельным процессом

#region 2. Программная подписка инвалидации
# Та же форма определения, что у IblockCacheInvalidator::eventDefinitions(). Само хранилище — массив в памяти демо.
$cache = ['offers' => 'cached offers', 'catalog' => 'cached catalog'];
$cacheEventDefinitions = [
    [
        'module' => 'iblock',
        'event' => 'OnAfterIBlockElementUpdate',
        'callback' => static function (array $fields) use (&$cache): void {
            $code = IblockCodes::code(iblockId: (int) ($fields['IBLOCK_ID'] ?? 0));
            if (($fields['RESULT'] ?? false) === true && $code !== null) {
                unset($cache[$code]);
            }
        },
        'sort' => 100,
        'compatible' => true,
        'contexts' => ['admin', 'cli'],
    ],
];
$offers = IblockCodes::id(code: 'offers');
$catalog = IblockCodes::id(code: 'catalog');
$banners = IblockCodes::id(code: 'banners');
#endregion 2. Программная подписка инвалидации

# Каждый прогон: сервисы демо настроены на контекст, init.php только регистрирует подписки.
$boot = static function (EventContext $context) use ($manifestPath, $cacheEventDefinitions): EventRegistrar {
    DemoServices::configure(manifestPath: $manifestPath, context: $context, cacheInvalidationDefinitions: $cacheEventDefinitions);
    require __DIR__ . '/local/php_interface/init.php';

    return DemoServices::get(id: EventRegistrar::class);
};

#region 3. Публичная витрина
DemoEvents::reset();
$userId = 77;
WishlistSync::$guest = ['boots', 'backpack'];
WishlistSync::$accounts = [$userId => ['backpack', 'compass']];

$publicRegistrar = $boot(context: EventContext::Public);
DemoEvents::expectSame(expected: 2, actual: $publicRegistrar->registeredCount(), label: 'public handler count');
DemoEvents::expectSame(expected: false, actual: class_exists(PriceAuditService::class, false), label: 'admin service class is not loaded on public hit');

# Соседний обработчик того же события добавлен позже, но с меньшим sort выполняется раньше.
EventManager::getInstance()->addEventHandlerCompatible(
    fromModuleId: 'main',
    eventType: 'OnUserLogin',
    callback: static function (): void {
        WishlistSync::$events[] = 'guest_data_transfer';
    },
    includeFile: false,
    sort: 100,
);

DemoEvents::dispatch(module: 'main', event: 'OnAfterUserAuthorize', args: [['user_fields' => ['ID' => (string) $userId], 'save' => true, 'applicationId' => '']]);
DemoEvents::dispatch(module: 'main', event: 'OnUserLogin', args: [(string) $userId, ['save' => true, 'applicationId' => '']]);
DemoEvents::expectSame(expected: ['guest_data_transfer', 'merge_wishlist'], actual: WishlistSync::$events, label: 'sort 100 runs before sort 1000 on OnUserLogin');
DemoEvents::expectSame(expected: ['backpack', 'compass', 'boots'], actual: WishlistSync::$accounts[$userId], label: 'wishlists merged without duplicates');
DemoEvents::expectSame(expected: [], actual: WishlistSync::$guest, label: 'guest wishlist cleared');
echo sprintf("[public]  Подписок: 2. Объединены списки избранного, дубликаты удалены: %s\n", implode(', ', WishlistSync::$accounts[$userId]));

WishlistSync::$guest = ['tent'];
WishlistSync::$events = [];
DemoEvents::dispatch(module: 'main', event: 'OnAfterUserAuthorize', args: [['user_fields' => [], 'save' => false]]);
DemoEvents::dispatch(module: 'main', event: 'OnUserLogin', args: [null, ['save' => false]]);
DemoEvents::expectSame(expected: ['guest_data_transfer'], actual: WishlistSync::$events, label: 'missing user ID is ignored');
DemoEvents::expectSame(expected: ['tent'], actual: WishlistSync::$guest, label: 'guest wishlist kept without user ID');
echo "[public]  Без ID пользователя объединение пропущено\n";
#endregion 3. Публичная витрина

#region 4. Административный раздел
DemoEvents::reset();
PriceAuditService::$instancesCreated = 0;
PriceAuditService::$auditLog = [];

$adminRegistrar = $boot(context: EventContext::Admin);
DemoEvents::expectSame(expected: 3, actual: $adminRegistrar->registeredCount(), label: 'admin handler count');
DemoEvents::expectSame(expected: 0, actual: PriceAuditService::$instancesCreated, label: 'lazy service not constructed at boot');

$menu = [['TEXT' => 'Сохранить']];
AdminPage::open(path: '/bitrix/admin/iblock_element_edit.php', query: ['IBLOCK_ID' => $banners]);
DemoEvents::dispatchMenu(items: $menu);
DemoEvents::expectSame(expected: 'Предпросмотр баннера на витрине', actual: $menu[1]['TEXT'] ?? null, label: 'banner form gets the preview button');

$foreign = [['TEXT' => 'Сохранить']];
AdminPage::open(path: AdminPage::path(), query: ['IBLOCK_ID' => $catalog]);
DemoEvents::dispatchMenu(items: $foreign);
AdminPage::open(path: '/bitrix/admin/user_edit.php', query: []);
DemoEvents::dispatchMenu(items: $foreign);
DemoEvents::expectSame(expected: [['TEXT' => 'Сохранить']], actual: $foreign, label: 'other admin pages keep their menu');
DemoEvents::expectSame(expected: 0, actual: PriceAuditService::$instancesCreated, label: 'lazy service still untouched after menu event');
echo sprintf("[admin]   Подписок: 3. На форме баннера добавлена кнопка «%s», другие страницы без изменений\n", $menu[1]['TEXT']);

DemoEvents::dispatch(module: 'iblock', event: 'OnAfterIBlockElementUpdate', args: [['ID' => 501, 'IBLOCK_ID' => $offers, 'RESULT' => false]]);
DemoEvents::expectSame(expected: [], actual: PriceAuditService::$auditLog, label: 'failed update is not audited');
DemoEvents::expectSame(expected: true, actual: isset($cache['offers']), label: 'failed update keeps the demo cache');

DemoEvents::dispatch(module: 'iblock', event: 'OnAfterIBlockElementUpdate', args: [['ID' => 501, 'IBLOCK_ID' => (string) $offers, 'RESULT' => true]]);
DemoEvents::expectSame(expected: 1, actual: PriceAuditService::$instancesCreated, label: 'lazy service constructed once on iblock event');
DemoEvents::expectSame(expected: ['[catalog.audit] updated element in offers'], actual: PriceAuditService::$auditLog, label: 'audit log entry');
DemoEvents::expectSame(expected: ['catalog' => 'cached catalog'], actual: $cache, label: 'demo cache entry for offers dropped');
echo sprintf("[admin]   Журнал аудита: %s. Из тестового кеша удалена запись offers\n", implode(', ', PriceAuditService::$auditLog));
#endregion 4. Административный раздел

#region 5. Импорт в CLI
DemoEvents::reset();
PriceAuditService::$instancesCreated = 0;
PriceAuditService::$auditLog = [];

$cliRegistrar = $boot(context: EventContext::Cli);
DemoEvents::expectSame(expected: 2, actual: $cliRegistrar->registeredCount(), label: 'cli handler count');

DemoEvents::dispatch(module: 'iblock', event: 'OnAfterIBlockElementUpdate', args: [['ID' => 502, 'IBLOCK_ID' => $catalog, 'RESULT' => true]]);
DemoEvents::expectSame(expected: 1, actual: PriceAuditService::$instancesCreated, label: 'lazy service constructed in cli');
DemoEvents::expectSame(expected: ['[catalog.audit] updated element in catalog'], actual: PriceAuditService::$auditLog, label: 'audit log entry in cli');
DemoEvents::expectSame(expected: [], actual: $cache, label: 'demo cache entry for catalog dropped');
echo sprintf("[cli]     Подписок: 2. Журнал аудита: %s. Из тестового кеша удалена запись catalog\n", implode(', ', PriceAuditService::$auditLog));
#endregion 5. Импорт в CLI

echo "OK: все проверки пройдены.\n";
