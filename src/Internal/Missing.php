<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Internal;

/**
 * Default of adapter parameters: marks an argument the caller did not pass.
 *
 * @internal
 */
enum Missing
{
    case Argument;
}
