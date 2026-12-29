<?php

declare(strict_types=1);

namespace Shop\Support;

use Proand\Bitrix\Events\EventContext;
use Proand\Bitrix\Events\EventRegistrar;
use Shop\Catalog\PriceAuditService;

# Автономная замена секции services из bitrix/.settings_extra.php и ServiceLocator.
# В приложении эти же фабрики описываются в bitrix/.settings_extra.php.
final class DemoServices
{
    private static ?EventRegistrar $registrar = null;

    /**
     * @param list<array{
     *     module: string,
     *     event: string,
     *     callback?: callable,
     *     sort?: int,
     *     compatible?: bool,
     *     contexts?: non-empty-list<string|EventContext>
     * }> $cacheInvalidationDefinitions
     */
    public static function configure(string $manifestPath, EventContext $context, array $cacheInvalidationDefinitions = []): void
    {
        #region Сервисы приложения
        self::$registrar = new EventRegistrar(
            manifestPath: $manifestPath,
            extraDefinitions: $cacheInvalidationDefinitions,
            # Ленивая фабрика заменяет контейнер: сервис аудита создаётся при первом событии.
            serviceResolver: static fn (string $class): object => match ($class) {
                PriceAuditService::class => new PriceAuditService(channel: 'catalog.audit'),
                default => new $class(),
            },
            contextDetector: static fn (): EventContext => $context,
        );
        #endregion Сервисы приложения
    }

    /**
     * @param class-string<EventRegistrar> $id
     */
    public static function get(string $id): EventRegistrar
    {
        if ($id !== EventRegistrar::class || self::$registrar === null) {
            throw new \RuntimeException(message: 'Demo service is not configured.');
        }

        return self::$registrar;
    }
}
