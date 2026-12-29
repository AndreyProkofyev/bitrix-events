<?php

declare(strict_types=1);

namespace Shop\Catalog;

use Proand\Bitrix\Events\AsEventListener;
use Proand\Bitrix\Events\EventContext;

final class WishlistSync
{
    /** @var list<string> */
    public static array $guest = [];

    /** @var array<int, list<string>> */
    public static array $accounts = [];

    /** @var list<string> */
    public static array $events = [];

    private static ?int $authorizedUserId = null;

    /** @var list<string> */
    private static array $captured = [];

    #region Избранное гостя
    # Запоминаем после авторизации избранное гостя, которое ещё хранит браузер.
    # Событие приходит после входа и передаёт один массив. Подписка нужна только на витрине, в Public.
    /**
     * @param array<array-key, mixed> $arUser
     */
    #[AsEventListener(
        module: 'main',
        event: 'OnAfterUserAuthorize',
        contexts: [EventContext::Public],
    )]
    public static function captureGuestWishlist(array $arUser): void
    {
        $fields = $arUser['user_fields'] ?? null;
        $userId = is_array($fields) ? self::userId(value: $fields['ID'] ?? null) : null;
        self::$authorizedUserId = $userId;
        self::$captured = $userId === null ? [] : self::$guest;
    }
    #endregion Избранное гостя

    #region Избранное
    # Вход на витрине: объединяем избранное гостя с избранным аккаунта.
    # Подписка только для Public. sort: 1000 — после обработчиков этого же события с меньшим sort, например переноса гостевых данных демо с sort: 100.
    /**
     * @param array<array-key, mixed> $params
     */
    #[AsEventListener(
        module: 'main',
        event: 'OnUserLogin',
        contexts: [EventContext::Public],
        sort: 1000,
    )]
    public static function mergeWishlistAfterBasketTransfer(int|string|null $userId, array $params = []): void
    {
        $userId = self::userId(value: $userId);
        if ($userId === null || $userId !== self::$authorizedUserId) {
            return;
        }

        self::$accounts[$userId] = array_values(array_unique([...self::$accounts[$userId] ?? [], ...self::$captured]));
        self::$guest = [];
        self::$events[] = 'merge_wishlist';
    }
    #endregion Избранное

    private static function userId(mixed $value): ?int
    {
        $userId = filter_var($value, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]);

        return $userId === false ? null : $userId;
    }
}
