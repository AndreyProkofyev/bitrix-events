# Примеры

Интернет-магазин товаров. На демо-данных сценарий показывает три задачи витрины:

- кнопка предпросмотра на форме баннера в административном разделе ([`OnAdminContextMenuShow`](https://dev.1c-bitrix.ru/api_help/main/events/onadmincontextmenushow.php), `Admin`);
- объединение избранного гостя и аккаунта после входа покупателя (`OnAfterUserAuthorize`, `OnUserLogin`, `Public`);
- аудит успешного обновления товара и сброс записи тестового кеша (`OnAfterIBlockElementUpdate`, `Admin` и `Cli`).

Четыре объявления собираются из классов. Пятая подписка передана программно. Сценарий задаёт контекст явно, поднимает новый менеджер на каждый прогон и проверяет, какие слушатели вызваны. Вызов обработчика инвалидации моделируется в памяти. Демо не подключает модуль магазина или хранилище кеша.

## Кейс 1. Избранное после входа

**Было.** Обе подписки и порядок вызова записаны в `init.php`, отдельно от класса.

```php
# local/php_interface/init.php

use Bitrix\Main\EventManager;
use Shop\Catalog\WishlistSync;

#region Избранное
if (PHP_SAPI !== 'cli' && !(defined('ADMIN_SECTION') && ADMIN_SECTION === true)) {
    EventManager::getInstance()->addEventHandlerCompatible(fromModuleId: 'main', eventType: 'OnAfterUserAuthorize', callback: [WishlistSync::class, 'captureGuestWishlist'], includeFile: false, sort: 100);
    EventManager::getInstance()->addEventHandlerCompatible(fromModuleId: 'main', eventType: 'OnUserLogin', callback: [WishlistSync::class, 'mergeWishlistAfterBasketTransfer'], includeFile: false, sort: 1000);
}
#endregion Избранное
```

**Стало.** Те же два правила подписки стоят над методами в [`WishlistSync.php`](storefront/local/classes/Catalog/WishlistSync.php).

```php
<?php

declare(strict_types=1);

# local/classes/Catalog/WishlistSync.php

namespace Shop\Catalog;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;

final class WishlistSync
{
    #region Избранное гостя
    # Запоминаем после авторизации избранное гостя, которое ещё хранит браузер.
    # Событие приходит после входа и передаёт один массив. Подписка нужна только на витрине, в Public.
    /**
     * @param array<array-key, mixed> $arUser
     */
    #[AsEventListener(module: 'main', event: 'OnAfterUserAuthorize', contexts: [EventContext::Public])]
    public static function captureGuestWishlist(array $arUser): void
    {
        $userId = $arUser['user_fields']['ID'] ?? null;
        # Без ID объединение не выполняется.
    }
    #endregion Избранное гостя

    #region Избранное
    # Вход на витрине: объединяем избранное гостя с избранным аккаунта.
    # Подписка только для Public. sort: 1000 — после обработчиков этого же события с меньшим sort, например переноса гостевых данных демо с sort: 100.
    /**
     * @param array<array-key, mixed> $params
     */
    #[AsEventListener(module: 'main', event: 'OnUserLogin', contexts: [EventContext::Public], sort: 1000)]
    public static function mergeWishlistAfterBasketTransfer(int|string|null $userId, array $params = []): void
    {
        # Объединение списков без дубликатов.
    }
    #endregion Избранное
}
```

`OnAfterUserAuthorize` получает массив после авторизации, ID лежит в `user_fields.ID`. `OnUserLogin` — отдельное событие с ID и параметрами. `sort` упорядочивает обработчики только внутри одного события. В демо соседний обработчик `OnUserLogin` с `sort: 100` выполняется раньше. Если порядок зависит от обработчика модуля, сверьте его событие и `sort` в своей установке.

## Кейс 2. Кнопка и аудит

[`BannerPreviewMenu.php`](storefront/local/classes/Admin/BannerPreviewMenu.php) добавляет кнопку по ссылке только на форме редактирования баннера. Страницу и параметры запроса даёт [`AdminPage.php`](storefront/local/classes/Admin/AdminPage.php): в демо их задаёт сценарий через `AdminPage::open()`, в проекте `path()` берёт `getRequestedPage()`, а `query()` — `getQuery()` у `Bitrix\Main\Context::getCurrent()->getRequest()`. [`PriceAuditService.php`](storefront/local/classes/Catalog/PriceAuditService.php) пишет аудит только при `RESULT === true` и определяет инфоблок по символьному коду через [`IblockCodes.php`](storefront/local/classes/Support/IblockCodes.php). Сравнение «было → стало» для обоих — в разделе «Кейсы» [README](../README.md#кейсы).

## Кейс 3. Подключение в проекте

Команды выполняются из корня сайта с `composer.json` и `vendor/`. Добавьте в `autoload.psr-4` запись `"Shop\\": "local/classes/"`, обновите автозагрузку и в `bitrix/.settings.php` до `return` подключите `require_once dirname(__DIR__) . '/vendor/autoload.php'`. Компиляция и веб-запрос идут в разных процессах.

Все сервисы приложения лежат в одной секции `services` файла `bitrix/.settings_extra.php`: она заменяет одноимённую секцию основного файла целиком. Файл без секретов хранится в Git через `!/bitrix/.settings_extra.php`.

```php
<?php

declare(strict_types=1);

# bitrix/.settings_extra.php

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Events\EventRegistrar;
use Shop\Catalog\PriceAuditService;

return [
    'services' => [
        'value' => [
            #region Сервисы приложения
            PriceAuditService::class => [
                'constructor' => static fn (): PriceAuditService => new PriceAuditService(channel: 'catalog.audit'),
            ],
            EventRegistrar::class => [
                'constructor' => static fn (): EventRegistrar => new EventRegistrar(
                    manifestPath: Application::getDocumentRoot() . '/local/var/cache/events.php',
                    # Резолвер вызывается при первом событии нестатического слушателя.
                    serviceResolver: static function (string $class): object {
                        $locator = ServiceLocator::getInstance();

                        return $locator->has(id: $class) ? $locator->get(id: $class) : new $class();
                    },
                ),
            ],
            #endregion Сервисы приложения
        ],
        'readonly' => true,
    ],
];
```

```php
<?php

declare(strict_types=1);

# local/php_interface/init.php

use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Events\EventRegistrar;

#region Регистрация подписок
ServiceLocator::getInstance()->get(id: EventRegistrar::class)->register();
#endregion Регистрация подписок
```

Веб-пролог и CLI с `prolog_before.php` подключают корневой `local/php_interface/init.php`. Скрипт с `start.php` регистрирует подписки явно после инициализации ядра. Чистая консоль с одним Composer-autoload не получает ни пролога, ни менеджера Битрикса.

Манифест собирается при деплое и исключается из Git правилом `/local/var/cache/`. В CI `--check` сверяет этот же файл с исходниками релиза и ничего не перезаписывает:

```sh
vendor/bin/bitrix-events compile --src=local/classes --out=local/var/cache/events.php
vendor/bin/bitrix-events compile --src=local/classes --out=local/var/cache/events.php --check
```

В автономном демо [`storefront/support/services.php`](storefront/support/services.php) заменяет секцию `services` и ServiceLocator, а [`storefront/local/php_interface/init.php`](storefront/local/php_interface/init.php) только вызывает `register()`. Сценарий настраивает сервисы на каждый контекст и подключает `init.php`.

## Что проверяет сценарий

1. **Сборка.** `bin/bitrix-events compile` собирает четыре слушателя отдельным процессом, `--check` подтверждает актуальность файла.
2. **Контексты.** В `Public` подписаны два обработчика `WishlistSync`, класс сервиса аудита не загружается. Регистратор при этом читает и проверяет весь манифест.
3. **Порядок.** На `OnUserLogin` обработчик с `sort: 100` выполняется раньше обработчика с `sort: 1000`.
4. **Избранное.** Списки гостя и аккаунта объединяются без дубликатов. Без ID пользователя объединение пропускается.
5. **Ссылки.** Кнопка появляется в меню формы баннера и не появляется на других страницах.
6. **Ленивый сервис.** `PriceAuditService` создаётся при первом событии `iblock`. Неудачное обновление в журнал не попадает, успешное записывается в `Admin` и `Cli`.
7. **Программная подписка.** Определение в формате `IblockCacheInvalidator::eventDefinitions()` удаляет запись из тестового кеша в памяти.

## Файлы

| Файл | Что показывает |
| --- | --- |
| [`storefront/run.php`](storefront/run.php) | Сборка и три контекста |
| [`storefront/local/php_interface/init.php`](storefront/local/php_interface/init.php) | Тонкая регистрация подписок |
| [`storefront/support/services.php`](storefront/support/services.php) | Сборка сервисов демо вместо ServiceLocator |
| [`storefront/local/classes/Admin/AdminPage.php`](storefront/local/classes/Admin/AdminPage.php) | Контекст административной страницы |
| [`storefront/local/classes/Admin/BannerPreviewMenu.php`](storefront/local/classes/Admin/BannerPreviewMenu.php) | Обработчик меню с аргументом по ссылке |
| [`storefront/local/classes/Catalog/WishlistSync.php`](storefront/local/classes/Catalog/WishlistSync.php) | Обработчики входа с явным `sort` |
| [`storefront/local/classes/Catalog/PriceAuditService.php`](storefront/local/classes/Catalog/PriceAuditService.php) | Ленивый invokable-сервис |
| [`storefront/local/classes/Support/IblockCodes.php`](storefront/local/classes/Support/IblockCodes.php) | Карта символьных кодов инфоблоков |
| [`storefront/support/bitrix.php`](storefront/support/bitrix.php) | Загрузчик `Shop\` и заглушка `EventManager` |

## Запуск

После `composer install` в корне пакета:

```sh
php examples/storefront/run.php
```
