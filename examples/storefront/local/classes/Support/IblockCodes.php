<?php

declare(strict_types=1);

namespace Shop\Support;

#region Карта символьных кодов инфоблоков
# Приложение знает инфоблоки по символьному коду. В проекте карта берётся из конфига или кеша резолвера.
final class IblockCodes
{
    /** @var array<string, int> */
    private static array $ids = [];

    public static function id(string $code): int
    {
        return self::$ids[$code] ??= count(self::$ids) + 1;
    }

    public static function code(int $iblockId): ?string
    {
        $code = array_search($iblockId, self::$ids, true);

        return $code === false ? null : $code;
    }
}
#endregion Карта символьных кодов инфоблоков
