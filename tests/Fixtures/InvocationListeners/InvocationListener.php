<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures\InvocationListeners;

use Proand\Bitrix\Events\AsEventListener;

final class InvocationListener
{
    /**
     * @param list<int> $items
     */
    #[AsEventListener(module: 'main', event: 'OnMixed')]
    public static function mixed(int $id, array &$items, int $step = 1): bool
    {
        $items[] = $id * $step;

        return false;
    }

    /**
     * @param list<int> $items
     */
    #[AsEventListener(module: 'main', event: 'OnLazyMixed')]
    public function lazyMixed(int $id, array &$items, int $step = 1): bool
    {
        return self::mixed(id: $id, items: $items, step: $step);
    }

    #[AsEventListener(module: 'main', event: 'OnWide')]
    public static function wide(int $a, int &$b, int $c, int $d, int $e, int $f, int &$g, int $h, int &$i, int $j = 10): int
    {
        $b += $a;
        $g += $c + $d;
        $i += $e + $f + $h;

        return $b + $g + $i + $j;
    }

    #[AsEventListener(module: 'main', event: 'OnLazyWide')]
    public function lazyWide(int $a, int &$b, int $c, int $d, int $e, int $f, int &$g, int $h, int &$i, int $j = 10): int
    {
        return self::wide(a: $a, b: $b, c: $c, d: $d, e: $e, f: $f, g: $g, h: $h, i: $i, j: $j);
    }

    /**
     * @return array<array-key, int>
     */
    #[AsEventListener(module: 'main', event: 'OnVariadic')]
    public static function variadic(int &$total, int ...$values): array
    {
        $total += array_sum($values);

        return $values;
    }

    /**
     * @return array<array-key, int>
     */
    #[AsEventListener(module: 'main', event: 'OnLazyVariadic')]
    public function lazyVariadic(int &$total, int ...$values): array
    {
        return self::variadic($total, ...$values);
    }

    #[AsEventListener(module: 'main', event: 'OnRefVariadic')]
    public static function refVariadic(int $a, int $b, int $c, int $d, int $e, int &...$values): int
    {
        foreach (array_keys($values) as $key) {
            $values[$key] += $a + $b + $c + $d + $e;
        }

        return count($values);
    }

    #[AsEventListener(module: 'main', event: 'OnLazyRefVariadic')]
    public function lazyRefVariadic(int $a, int $b, int $c, int $d, int $e, int &...$values): int
    {
        return self::refVariadic($a, $b, $c, $d, $e, ...$values);
    }

    /**
     * @return array<array-key, int>
     */
    #[AsEventListener(module: 'main', event: 'OnValues')]
    public static function values(int $id, int ...$more): array
    {
        return [$id, ...$more];
    }

    /**
     * @return array<array-key, int>
     */
    #[AsEventListener(module: 'main', event: 'OnLazyValues')]
    public function lazyValues(int $id, int ...$more): array
    {
        return self::values($id, ...$more);
    }
}
