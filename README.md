# Bitrix Events

В Symfony и Laravel слушатели событий объявляются прямо рядом с кодом обработчика через атрибуты, а список подписок собирается контейнером заранее. В 1С-Битрикс такого инструментария из коробки нет: подписки годами копятся в `local/php_interface/init.php` вместе с проверками `ADMIN_SECTION`, `PHP_SAPI` и сборкой объектов на каждый хит, а итоговый набор обработчиков нельзя даже сверить до запуска.

**Bitrix Events** — часть серии пакетов, в которых я переношу на Битрикс привычный инструментарий PHP-фреймворков поверх штатного API ядра. Пакет собирает объявления `#[AsEventListener]` в PHP-манифест при деплое, а на запросе выбирает подписки текущего контекста (`Public`, `Admin`, `Cli`) и передаёт их штатному [`EventManager`](https://docs.1c-bitrix.ru/api/classes/Bitrix-Main-EventManager.html), создавая сервисы лениво при первом событии. Для одной кнопки в админке достаточно условия в `init.php`, но как только подписок становятся десятки, манифест держит правила регистрации рядом со слушателями и делает их проверяемым артефактом сборки.

## Какую проблему решает пакет

В проекте с несколькими точками входа подписки на события обычно копятся в `local/php_interface/init.php`: рядом лежат вызовы `addEventHandlerCompatible()`, проверки `ADMIN_SECTION` и сборка объектов-обработчиков.

- Правило подписки и слушатель живут в разных файлах. При переносе класса одну из сторон легко забыть.
- Условия по контексту пишутся вручную в каждой подписке и со временем расходятся.
- Объект, созданный прямо в аргументе `addEventHandlerCompatible()`, собирается на каждом запросе, даже если событие не наступит.
- Итоговый набор подписок виден только во время выполнения через `EventManager::findEventHandlers()`. До выкладки его нельзя сверить с исходниками.

Пакет переносит объявление к слушателю и превращает его в проверяемый артефакт сборки. Отправка событий, порядок по `sort` и передача аргументов остаются за ядром Битрикса.

## Что даёт пакет

- **Атрибут `#[AsEventListener]`:** модуль, событие, контексты, `sort` и режим `compatible` объявляются у публичного метода класса или трейта либо у класса с `__invoke()`. Атрибут повторяемый.
- **Компилируемый манифест:** `ManifestCompiler` читает атрибуты и сигнатуры слушателей при сборке. На запросе `EventRegistrar` подключает готовый файл через `require` и не ищет атрибуты.
- **Контексты `Public` / `Admin` / `Cli`:** в `EventManager` попадают только подписки текущего контекста.
- **Ленивые сервисы:** нестатический слушатель создаётся через `serviceResolver` при первом событии и переиспользуется этим экземпляром регистратора.
- **Программные подписки:** `extraDefinitions` принимает определения других сервисов, например `IblockCacheInvalidator::eventDefinitions()` из `proand/bitrix-cache`, и фильтрует их по тем же правилам.
- **Прозрачный вызов:** обёртки ленивых сервисов и логирования передают аргументы так же, как прямой вызов ядра: с приведением числовых строк, именованными аргументами и ссылками в смешанных сигнатурах вроде `(int $id, array &$items)`.
- **Наблюдаемость:** необязательный [PSR-3](https://www.php-fig.org/psr/psr-3/) логгер и `onError`. Сбой слушателя даёт одну запись с техническими метаданными.
- **Проверка в CI:** `compile --check` сверяет собранный манифест с исходниками релиза.

## Кейсы

### Кнопка предпросмотра на форме баннера

**Было.** В `local/php_interface/init.php` проверяем административный раздел и подписываем один метод. Для новой подписки приходится редактировать файл регистрации и класс слушателя.

```php
# local/php_interface/init.php

use Bitrix\Main\EventManager;
use Shop\Admin\BannerPreviewMenu;

#region Предпросмотр баннера
if (defined('ADMIN_SECTION') && ADMIN_SECTION === true) {
    EventManager::getInstance()->addEventHandlerCompatible(fromModuleId: 'main', eventType: 'OnAdminContextMenuShow', callback: [BannerPreviewMenu::class, 'addPreviewButton']);
}
#endregion Предпросмотр баннера
```

**Стало.** У того же метода в `local/classes/Admin/BannerPreviewMenu.php` атрибут хранит правило подписки. Сам метод проверяет, что открыта форма нужного баннера.

```php
<?php

declare(strict_types=1);

# local/classes/Admin/BannerPreviewMenu.php

namespace Shop\Admin;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;
use Shop\Support\IblockCodes;

final class BannerPreviewMenu
{
    #region Предпросмотр баннера
    # Добавляем кнопку предпросмотра на форме баннера.
    # Пункты меню меняются по ссылке. Подписка нужна только в Admin.
    /**
     * @param array<array-key, array<string, mixed>> $items
     */
    #[AsEventListener(module: 'main', event: 'OnAdminContextMenuShow', contexts: [EventContext::Admin])]
    public static function addPreviewButton(array &$items): void
    {
        if (AdminPage::path() !== '/bitrix/admin/iblock_element_edit.php' || (int) AdminPage::query(name: 'IBLOCK_ID') !== IblockCodes::id(code: 'banners')) {
            return;
        }

        $items[] = ['TEXT' => 'Предпросмотр баннера на витрине', 'LINK' => '/?banner_preview=1'];
    }
    #endregion Предпросмотр баннера
}
```

Контекст ограничивает регистрацию административным разделом, а выбор страницы остаётся задачей метода: событие `OnAdminContextMenuShow` вызывается для любого контекстного меню. `AdminPage` — адаптер приложения над текущим запросом. В проекте `path()` возвращает `Bitrix\Main\Context::getCurrent()->getRequest()->getRequestedPage()`, а `query(name: 'IBLOCK_ID')` — `getQuery(name: 'IBLOCK_ID')` того же запроса. В автономном демо значения задаёт сценарий. Так же объявляется любой обработчик, нужный только части точек входа: синхронизация при входе покупателя — `Public`, аудит правок и импорта — `Admin` и `Cli`.

### Аудит обновления товара

**Было.** Сервис аудита собирается в `init.php` в момент подписки.

```php
# local/php_interface/init.php

use Bitrix\Main\EventManager;
use Shop\Catalog\PriceAuditService;

#region Аудит товара
if (PHP_SAPI === 'cli' || (defined('ADMIN_SECTION') && ADMIN_SECTION === true)) {
    EventManager::getInstance()->addEventHandlerCompatible(fromModuleId: 'iblock', eventType: 'OnAfterIBlockElementUpdate', callback: new PriceAuditService(channel: 'catalog.audit'), includeFile: false, sort: 200);
}
#endregion Аудит товара
```

**Стало.** Атрибут на классе означает вызов публичного `__invoke()`. Зависимости сервис получает из контейнера, а создаётся он только при первом событии.

```php
<?php

declare(strict_types=1);

# local/classes/Catalog/PriceAuditService.php

namespace Shop\Catalog;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;
use Shop\Support\IblockCodes;

#region Аудит товара
# Фиксируем успешное обновление товара.
# В этом примере изменения выполняют редактор в Admin и импорт в Cli. sort: 200 ставит аудит после подписок того же события со стандартным sort: 100.
#[AsEventListener(module: 'iblock', event: 'OnAfterIBlockElementUpdate', contexts: [EventContext::Admin, EventContext::Cli], sort: 200)]
final class PriceAuditService
{
    public function __construct(private readonly string $channel)
    {
    }

    /**
     * @param array<array-key, mixed> $fields
     */
    public function __invoke(array $fields): void
    {
        $code = IblockCodes::code(iblockId: (int) ($fields['IBLOCK_ID'] ?? 0));
        if (($fields['RESULT'] ?? false) !== true || $code === null) {
            return;
        }

        # Запись в журнал $this->channel по инфоблоку $code.
    }
}
#endregion Аудит товара
```

`OnAfterIBlockElementUpdate` вызывается и при неудачном обновлении, поэтому сервис проверяет `RESULT`. Символьный код инфоблока даёт резолвер приложения. Тот же подход подходит для уведомлений, пересчёта агрегатов и синхронизации с внешними системами: слушатель остаётся обычным сервисом контейнера.

### Другие кейсы

| Задача | Как решается |
| --- | --- |
| Объединить избранное гостя и аккаунта после входа | Слушатели `OnAfterUserAuthorize` и `OnUserLogin` только для `Public`, явный `sort` внутри одного события |
| Сбросить записи внешнего кеша после изменения товара | Программные подписки `proand/bitrix-cache` через `extraDefinitions` с той же фильтрацией по контексту |
| Обработать сохранение заказа через D7 | `compatible: false`, метод принимает `Bitrix\Main\Event` и возвращает `EventResult` |

Разбор сценария витрины — в [examples/README.md](examples/README.md).

## Установка

Нужны PHP `^8.3`, расширение `tokenizer`, Composer и 1С-Битрикс с `Bitrix\Main\EventManager`. Для тестов и примера Битрикс не нужен.

В каталоге приложения с `composer.json`:

```sh
composer require proand/bitrix-events:^0.1
```

Если пакет ещё не доступен в Packagist, подключите репозиторий [GitHub](https://github.com/AndreyProkofyev/bitrix-events) перед этой командой:

```sh
composer config repositories.events vcs https://github.com/AndreyProkofyev/bitrix-events.git
```

## Подключение

Команды ниже выполняются из корня сайта с `composer.json` и `vendor/`. Для классов примера добавьте в `autoload.psr-4` запись `"Shop\\": "local/classes/"` и обновите автозагрузку. В `bitrix/.settings.php` до `return` подключите `require_once dirname(__DIR__) . '/vendor/autoload.php'`. Если Composer расположен в `local/`, согласуйте путь, PSR-4 и рабочую директорию команд. Компиляция и веб-запрос выполняются в разных процессах, поэтому без этой карты классы слушателей на запросе не найдутся.

### ServiceLocator и `bitrix/.settings_extra.php`

Сервисы приложения храните в одной секции `services` файла `bitrix/.settings_extra.php`. Секция заменяет одноимённую секцию основного файла целиком. Сохраните все нужные регистрации. Файл приложения без секретов храните в Git, для правила `/bitrix/*` добавьте `!/bitrix/.settings_extra.php`. При наличии `local/.settings_extra.php` ядро выберет его первым. После штатной перезаписи `.settings.php` проверяйте раннее подключение автозагрузчика.

```php
<?php

declare(strict_types=1);

# bitrix/.settings_extra.php

use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Events\EventRegistrar;
use Shop\Catalog\PriceAuditService;
use Shop\Catalog\PriceCalculator;

return [
    'services' => [
        'value' => [
            #region Сервисы приложения
            # Уже существующие регистрации остаются в этой же секции.
            PriceCalculator::class => [
                'constructor' => static fn (): PriceCalculator => new PriceCalculator(),
            ],
            PriceAuditService::class => [
                'constructor' => static fn (): PriceAuditService => new PriceAuditService(channel: 'catalog.audit'),
            ],
            #endregion Сервисы приложения

            #region Регистратор событий
            EventRegistrar::class => [
                'constructor' => static fn (): EventRegistrar => new EventRegistrar(
                    manifestPath: Application::getDocumentRoot() . '/local/var/cache/events.php',
                    # Резолвер вызывается при первом событии нестатического слушателя, а не при регистрации.
                    serviceResolver: static function (string $class): object {
                        $locator = ServiceLocator::getInstance();

                        return $locator->has(id: $class) ? $locator->get(id: $class) : new $class();
                    },
                ),
            ],
            #endregion Регистратор событий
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

### Пролог, CLI и консоль

Веб-пролог и CLI с `prolog_before.php` подключают корневой `local/php_interface/init.php`. Отдельный скрипт с `start.php` выполняет регистрацию явно после инициализации ядра. Чистая консоль с одним Composer-autoload не получает ни пролога, ни менеджера Битрикса. Команда сборки обходится без пролога, если сами классы можно загрузить автономно.

### Манифест

При сборке релиза запустите `vendor/bin/bitrix-events compile --src=local/classes --out=local/var/cache/events.php`. `--src` можно повторять. Чтобы манифест пересобирался сам, опишите команды в `scripts` корневого `composer.json`:

```json
{
    "autoload": {"psr-4": {"Shop\\": "local/classes/"}},
    "scripts": {
        "events-compile": "@php vendor/bin/bitrix-events compile --src=local/classes --out=local/var/cache/events.php",
        "events-check": "@php vendor/bin/bitrix-events compile --src=local/classes --out=local/var/cache/events.php --check",
        "post-autoload-dump": ["@events-compile"]
    }
}
```

`post-autoload-dump` срабатывает после `composer install`, `composer update` и `composer dump-autoload`, поэтому манифест пересобирается на деплое и при каждой перегенерации автозагрузки. `composer events-check` завершается с ненулевым кодом, если манифест отсутствует или устарел: запускайте его в CI. Каталог манифеста должен быть доступен процессу сборки на запись, закрыт от веба (`location ^~ /local/var/ { deny all; }`) и исключён из Git. Если Composer расположен в `local/`, пути в скриптах задаются относительно `local/`: `--src=classes` и `--out=var/cache/events.php`.

В CI передайте полученный файл вместе с теми же исходниками и выполните команду с `--check`. Файл не перезаписывается. Проверка чистого checkout без артефакта вернёт `1`. Повторная генерация прямо перед проверкой старого файла скроет рассинхронизацию.

```sh
vendor/bin/bitrix-events compile --src=local/classes --out=local/var/cache/events.php --check
```

Коды выхода: `0` — успех, `1` — ошибка сборки или расхождение, `2` — неверные аргументы. `--out` принимает только путь к локальному файлу `.php`: иной путь, например `listeners.inc`, отклоняется с кодом `1` и при сборке, и при `--check`, потому что регистратор такой файл не загрузит.

Пересобирайте манифест и проверяйте его командой `--check` при каждой установке, обновлении и откате релиза: откат кода приложения или пакета без пересборки оставляет манифест от другой версии. Если OPcache веб-процессов работает с `opcache.validate_timestamps=0`, после пересборки сбросьте его (`opcache_invalidate()` в этих процессах или reload PHP-FPM) либо кладите манифест в каталог нового релиза. `opcache_invalidate()` из CLI-скрипта деплоя кеш PHP-FPM не затрагивает.

Манифест возвращает массив `['schema' => 2, 'listeners' => [...]]`. Каждая запись содержит `module`, `event`, `class`, `method`, `static`, `sort`, `compatible`, `contexts` и `references`. Поле `references` описывает передачу параметров: `v` — по значению, `r` — по ссылке, завершающий `&` — ссылочный variadic, хвостовые `v` опускаются. Для `(int $id, array &$items)` это `vr`. Если `references` не пуст, компилятор добавляет в запись `adapter` — замыкание с теми же именами параметров и позициями ссылок. Манифест прежней схемы 1 и старый плоский список слушателей регистратор отклоняет: после обновления пакета пересоберите файл командой `compile`.

Регистратор доверяет файлу релиза. Если непустой путь отсутствует, загрузка прервётся до регистрации дополнительных подписок. Если остался валидный старый манифест, будут использованы прежние правила. Новый слушатель может не сработать, удалённый метод приведёт к ошибке регистрации. Проверка сравнивает байты нового экспорта с файлом, изменение только тела метода обычно не меняет экспорт.

`ManifestCompiler::isUpToDate()` работает со снимком классов текущего PHP-процесса. Если исходник изменился после предыдущей сборки в том же процессе, компилятор завершится ошибкой. Изменённые исходники сверяйте новым процессом, как это делает `bin/bitrix-events`.

### Связка с `proand/bitrix-cache`

Пакеты не зависят друг от друга. Инвалидатор и регистратор описываются в одной секции `services`. Выберите один способ подписки: либо `extraDefinitions`, либо собственный `register()` инвалидатора.

```php
<?php

declare(strict_types=1);

# bitrix/.settings_extra.php

use App\Log\AppLogger;
use Bitrix\Main\Application;
use Bitrix\Main\DI\ServiceLocator;
use Proand\Bitrix\Cache\IblockCacheInvalidator;
use Proand\Bitrix\Cache\TaggedCache;
use Proand\Bitrix\Events\EventRegistrar;
use Psr\Log\LoggerInterface;

return [
    'services' => [
        'value' => [
            #region Подписки инвалидатора
            # Остальные сервисы приложения, включая TaggedCache, остаются в этой же секции.
            LoggerInterface::class => [
                'className' => AppLogger::class,
            ],
            IblockCacheInvalidator::class => [
                'constructor' => static fn (): IblockCacheInvalidator => new IblockCacheInvalidator(
                    cache: ServiceLocator::getInstance()->get(id: TaggedCache::class),
                    # Отказ сброса записывает сам инвалидатор, сохранение элемента продолжается.
                    logger: ServiceLocator::getInstance()->get(id: LoggerInterface::class),
                ),
            ],
            EventRegistrar::class => [
                'constructor' => static fn (): EventRegistrar => new EventRegistrar(
                    manifestPath: Application::getDocumentRoot() . '/local/var/cache/events.php',
                    extraDefinitions: ServiceLocator::getInstance()->get(id: IblockCacheInvalidator::class)->eventDefinitions(),
                    serviceResolver: static function (string $class): object {
                        $locator = ServiceLocator::getInstance();

                        return $locator->has(id: $class) ? $locator->get(id: $class) : new $class();
                    },
                    logger: ServiceLocator::getInstance()->get(id: LoggerInterface::class),
                ),
            ],
            #endregion Подписки инвалидатора
        ],
        'readonly' => true,
    ],
];
```

`eventDefinitions()` учитывает `onlyAdminAndCli`, но не `contextMatcher`. Сам инвалидатор создаётся при сборке регистратора, даже если все его подписки будут пропущены. Отказ инвалидации обрабатывает инвалидатор: он пишет одну запись `error` и не выпускает исключение наружу, поэтому регистратор его не повторяет. Передайте логгер инвалидатору; регистратор может использовать тот же экземпляр для остальных слушателей.

### Без DI

Если в проекте нет секции `services`, `EventRegistrar::boot()` можно вызвать напрямую. Это временный вариант: сборку сервисов лучше перенести в контейнер.

```php
<?php

declare(strict_types=1);

# local/php_interface/handlers.php

use Bitrix\Main\Application;
use Proand\Bitrix\Events\EventRegistrar;
use Shop\Catalog\PriceAuditService;

#region Регистрация без контейнера
EventRegistrar::boot(
    manifestPath: Application::getDocumentRoot() . '/local/var/cache/events.php',
    serviceResolver: static fn (string $class): object => match ($class) {
        PriceAuditService::class => new PriceAuditService(channel: 'catalog.audit'),
        default => new $class(),
    },
);
#endregion Регистрация без контейнера
```

## Контексты, порядок и режим вызова

| Точка входа на момент `register()` | Контекст |
| --- | --- |
| `PHP_SAPI === 'cli'`, в том числе cron, даже с `ADMIN_SECTION` | `Cli` |
| Веб с `ADMIN_SECTION === true`, включая AJAX админки | `Admin` |
| Остальной веб: витрина, AJAX, REST, cron по HTTP | `Public` |
| Агент на хите | Контекст исходного хита |

Контекст определяется один раз при регистрации и не проверяет права доступа. Если товар меняется через REST или публичный хит, подписка только для `Admin` и `Cli` пропустит это изменение. Для таких событий оставьте все нужные контексты или передайте `contextDetector`, опирающийся на доверенные сведения о точке входа. Без `contexts` слушатель подписывается во всех трёх контекстах. Пустой список — ошибка и в атрибуте, и в `extraDefinitions`.

Для старого обработчика с аргументами события оставьте `compatible: true`. Для события, отправленного через `Event::send()`, укажите `compatible: false`, если метод принимает объект `Bitrix\Main\Event` и работает с `EventResult`. Переключение `compatible` не превращает старое событие в D7. Меньший `sort` выполняется раньше в рамках одного события, по умолчанию `100`. Для зависимости от другого обработчика проверьте его событие и сортировку в данной установке.

## Сборка и регистрация

- **Что находит компилятор.** Методы классов и методы трейтов, которые эти классы используют. Один трейт даёт подписку для каждого класса-потребителя. Псевдоним метода трейта (`use T { handle as onUpdate; }`) отдельной подпиской не становится, в том числе во вложенных трейтах: подписывается только исходное имя метода. Если класс или вложенный трейт объявил собственный метод с именем исходного метода или псевдонима, учитываются атрибуты этого собственного метода. Смена видимости исходного метода (`handle as protected`) проверяется как обычно. `#[AsEventListener]` на `enum`, интерфейсе, анонимном классе, самом трейте или трейте без потребителя останавливает сборку с диагностикой. Также отклоняются приватные методы, конструкторы, абстрактные классы и класс без публичного `__invoke()`.
- **Исходники.** Нечитаемый файл, синтаксическая ошибка, два файла с одним FQCN или класс, загруженный из другого файла, прерывают сборку. Прежний манифест сохраняется. Сканируйте каталоги классов, а не весь веб-корень: при сборке файлы слушателей подключаются и исполняют свой верхнеуровневый код.
- **Проверка определений.** Структура манифеста и `extraDefinitions` проверяется до фильтрации по контексту: типы полей, имена классов и методов, форма `callback`. Классы неактивных контекстов при этом не загружаются. Для активных подписок до изменения `EventManager` проверяются наличие класса и то, что метод публичный и соответствует признаку `static`. Непубличный метод отклоняется и у класса с `__callStatic()`. Ошибка называет источник, индекс и поле: `extraDefinitions[1].contexts`, и не оставляет подписок. В `extraDefinitions` умолчания действуют только для отсутствующих ключей, цель задаётся ровно одним способом — `callback` или `class` с `method`. Соответствие манифеста исходникам релиза подтверждает только `compile --check`.
- **Атомарность регистрации.** Сначала готовятся все подписки, затем они добавляются в `EventManager`. При отказе менеджера добавленные этим вызовом обработчики снимаются. Снятие засчитывается, только если `removeEventHandler()` вернул `true`. Если снятие хотя бы одного обработчика не подтверждено, до конца процесса любой регистратор, включая новый экземпляр и повторный `boot()`, отказывается подписывать обработчики в этот `EventManager` и выбрасывает `RuntimeException`, чтобы не создать дубли. После подтверждённого отката регистрацию можно повторить. После успеха повторный `register()` того же экземпляра возвращает прежнее число. Успешно зарегистрированные экземпляры друг о друге не знают.
- **Автозагрузка.** На запросе загружаются классы активных слушателей. Поиск атрибутов и анализ сигнатур скомпилированных слушателей выполнены при сборке. Reflection на запросе используется для активных `extraDefinitions`: целей `class` + `method` и обёрнутых `callback`. У скомпилированного статического слушателя она нужна лишь для проверки `static`, если его класс объявляет `__callStatic()`.
- **Передача аргументов.** Обёртка вызывает слушателя через `call_user_func_array()` без строгого режима, как ядро Битрикса, поэтому строка `"7"` по-прежнему принимается параметром `int`. У скомпилированных слушателей адаптер повторяет имена параметров и позиции ссылок без ограничения их числа. Для `extraDefinitions` адаптеры объявлены в пакете заранее: ссылочные параметры поддерживаются в первых шести позициях, ссылочный variadic — после не более чем четырёх параметров, а именованный аргумент на месте ссылочного параметра передаётся по значению. Более широкая сигнатура `extraDefinitions` отклоняется до подписки, если слушатель нужно обернуть. Такие слушатели объявляйте через `#[AsEventListener]`.

## Отказы и наблюдаемость

Владелец записи об исключении, вышедшем из слушателя, — регистратор. На один сбой он пишет одну запись `error` с модулем, событием, классом, методом, классом и кодом исключения. Сообщение исключения, цепочка и аргументы события в журнал не попадают. Слушатели не должны сами логировать исключение, которое пробрасывают дальше.

`onError` получает исходное исключение один раз и служит для реакции, например отправки в систему мониторинга. После `onError` обработчик возвращает `null`: это не отмена операции через `false` и не `EventResult::ERROR`. Без `onError` исключение пробрасывается. Сбой самого логгера не подменяет результат слушателя и не мешает `onError`.

| Уровень | Событие |
| --- | --- |
| `debug` | Итог регистрации: контекст, число подписок и пропусков |
| `info` | Манифест записан |
| `warning` | Пустой манифест, отсутствующий или устаревший манифест при проверке, откат регистрации |
| `error` | Сбой слушателя |

Без `onError` и с `NullLogger` по умолчанию статические методы и `callback` регистрируются напрямую.

## Границы применения

- Пакет только регистрирует слушателей. Событие, которое ядро не отправляет, например при прямой записи в базу, не вызовет слушателя.
- Для подписок устанавливаемого модуля предпочтительнее штатная `registerEventHandler()` с записью в `b_module_to_module`.
- Регистрация через манифест не быстрее ручных вызовов `EventManager`. Ценность пакета — в организации подписок, проверяемости и наблюдаемости.
- Экземпляры сервисов живут столько же, сколько регистратор. В долгоживущем процессе не подписывайте новый набор на каждую задачу.

## Совместимость

| Зависимость | Диапазон в `composer.json` | Как учтены различия версий |
| --- | --- | --- |
| `php` | `^8.3` | Проверяется на 8.3 и 8.4 |
| `ext-tokenizer` | `*` | Нужен компилятору для разбора исходников |
| `psr/log` | `^1.1 \|\| ^2.0 \|\| ^3.0` | Вызовы собраны в одном внутреннем классе `LoggerAdapter` |

`LoggerAdapter` вызывает `log()` позиционно, поэтому реализации PSR-3 с другими именами параметров и наследники `NullLogger` работают одинаково во всех ветках. CI прогоняет тесты, PHPStan и Rector на минимальных и последних допустимых зависимостях.

## Безопасность

- **Подключение файлов.** Пакет исполняет внешний PHP только в двух случаях: `EventRegistrar` загружает манифест, а `ManifestCompiler` при сборке загружает исходник слушателя, если автозагрузчик его не нашёл. Оба случая проходят через один внутренний загрузчик `TrustedFile`: он принимает только читаемый локальный файл `.php`, отклоняет обёртки потоков вроде `php://` и подключает файл по разрешённому абсолютному пути. Содержимое файла загрузчик не проверяет.
- **Манифест исполняется как PHP.** Структурная проверка идёт после подключения `local/var/cache/events.php`. Право записи в этот файл равносильно выполнению кода. Писать в `local/var/cache/` должен только процесс деплоя; компилятор создаёт файл с правами `0644`. Веб-серверу доступ к каталогу лучше закрыть: `location ^~ /local/var/ { deny all; }`.
- **Генерация.** Значения манифеста выводятся через `var_export`. Адаптеры ссылочных параметров компилятор записывает в манифест при сборке, имена параметров перед этим проверяются как идентификаторы PHP. На запросе код не генерируется.
- **Журнал.** В записях нет аргументов событий, сообщений исключений и стека. Полное исключение получает `onError`, а без него — код, вызвавший событие.
- **Зависимости.** CI выполняет `composer audit` на минимальных и последних допустимых версиях, запрещает в `src/` десериализацию, `eval` и запуск процессов и проверяет, что единственное подключение файла — выражение `return require $file;` в `TrustedFile`. Обновлениями занимается Dependabot.

Порядок сообщения об уязвимостях описан в [SECURITY.md](SECURITY.md).

## Проверки

```sh
composer install
composer audit
composer test
composer analyse
composer rector:check
```

[Изменения версии](CHANGELOG.md)

## Когда пакет не нужен

Для нескольких подписок с одним условием достаточно штатного `EventManager` и проверки в `init.php`.

## Попробовать без Битрикса

Пример работает на чистом PHP 8.3+ с заглушкой `EventManager`:

```sh
composer install
php examples/storefront/run.php
```

Четыре объявления собираются из классов. Пятая подписка передана программно. Сценарий задаёт контекст явно, поднимает новый менеджер на каждый прогон и проверяет, какие слушатели вызваны. Вызов обработчика инвалидации моделируется в памяти. Демо не подключает модуль магазина или хранилище кеша.

| Контекст | Подписок | Что проверяется |
| --- | --- | --- |
| `Public` | `2` | Избранное гостя и аккаунта объединено, `sort: 100` выполняется раньше `sort: 1000` на одном событии |
| `Admin` | `3` | Кнопка только на форме баннера, аудит успешного обновления, удаление записи тестового кеша |
| `Cli` | `2` | Журнал аудита импорта и удаление записи тестового кеша |

Разбор сценария — в [examples/README.md](examples/README.md).
