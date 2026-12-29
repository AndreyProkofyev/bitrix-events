<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events;

/**
 * Execution context of a Bitrix request or CLI command.
 */
enum EventContext: string
{
    case Public = 'public';
    case Admin = 'admin';
    case Cli = 'cli';

    /**
     * @return list<self>
     */
    public static function all(): array
    {
        return [self::Public, self::Admin, self::Cli];
    }

    /**
     * @return list<self>
     */
    public static function adminAndCli(): array
    {
        return [self::Admin, self::Cli];
    }

    /**
     * @return list<string>
     */
    public static function values(self ...$contexts): array
    {
        return array_map(static fn (self $context): string => $context->value, $contexts);
    }
}
