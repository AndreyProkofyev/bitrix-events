<?php

declare(strict_types=1);

namespace Shop\Admin;

# Текущая страница административного раздела и параметры её запроса.
# Демо задаёт их через open(). В приложении path() возвращает Bitrix\Main\Context::getCurrent()->getRequest()->getRequestedPage(),
# а query() — $request->getQuery('IBLOCK_ID').
final class AdminPage
{
    private static string $path = '';

    /** @var array<string, int|string> */
    private static array $query = [];

    /**
     * @param array<string, int|string> $query
     */
    public static function open(string $path, array $query): void
    {
        self::$path = $path;
        self::$query = $query;
    }

    public static function path(): string
    {
        return self::$path;
    }

    public static function query(string $name): int|string|null
    {
        return self::$query[$name] ?? null;
    }
}
