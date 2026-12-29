<?php

# This file deliberately has no strict_types declaration. Bitrix calls event handlers with
# call_user_func_array() from non-strict code, so a listener receives coerced scalars such as "7".
# Forwarding from a strict file would turn that coercion into a TypeError.

namespace Proand\Bitrix\Events\Internal;

use Closure;
use Throwable;

/**
 * Calls a listener with forwarded arguments, keeping references stored inside the list.
 *
 * @internal
 */
final readonly class Invocation
{
    /**
     * @param Closure(): callable $target
     * @param (Closure(Throwable): null)|null $onFailure
     * @param list<string> $names Names of the listener's fixed parameters for prebuilt adapters.
     */
    public function __construct(
        private Closure $target,
        private ?Closure $onFailure,
        private array $names = [],
    ) {}

    /**
     * @param array<array-key, mixed> $arguments
     */
    public function invoke(array $arguments): mixed
    {
        if ($this->onFailure === null) {
            return call_user_func_array(($this->target)(), $arguments);
        }

        try {
            return call_user_func_array(($this->target)(), $arguments);
        } catch (Throwable $error) {
            return ($this->onFailure)($error);
        }
    }

    /**
     * Forwards the parameters of an adapter whose fixed parameters mirror the listener's.
     *
     * @param list<mixed> $fixed Every fixed adapter parameter; references are stored inside the list.
     * @param array<array-key, mixed> $rest Arguments received by the adapter's variadic parameter.
     * @param list<string>|null $names Names of the listener's fixed parameters.
     */
    public function forward(array $fixed, array &$rest, ?array $names = null): mixed
    {
        $names ??= $this->names;
        $count = count($fixed);
        $arguments = [];
        $named = false;
        for ($i = 0; $i < $count; $i++) {
            if ($fixed[$i] === Missing::Argument) {
                $named = true;
                continue;
            }
            $key = $named ? $names[$i] : $i;
            $arguments[$key] = &$fixed[$i];
        }

        foreach (array_keys($rest) as $key) {
            $arguments[is_int($key) ? $count + $key : $key] = &$rest[$key];
        }

        return $this->invoke(arguments: $arguments);
    }
}
