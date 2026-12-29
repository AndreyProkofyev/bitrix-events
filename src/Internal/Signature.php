<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Internal;

use Closure;
use InvalidArgumentException;
use ReflectionFunctionAbstract;

/**
 * By-reference layout of listener parameters and the adapters that forward them.
 *
 * The layout is a string: "v" for a value parameter, "r" for a reference parameter.
 * Trailing value parameters are omitted. A final "&" marks a by-reference variadic.
 *
 * Compiled listeners get an exact adapter written into the manifest at build time: it repeats
 * the listener's parameter names and reference positions without a limit on their number.
 * Dynamic extraDefinitions use prebuilt adapters, so wrapping never generates code at runtime.
 *
 * @internal
 */
final class Signature
{
    public const int MAX_REFERENCE_POSITIONS = 6;
    public const int MAX_BEFORE_VARIADIC_REFERENCE = 4;

    private const array RESERVED = ['this', 'GLOBALS', '_SERVER', '_GET', '_POST', '_FILES', '_COOKIE', '_SESSION', '_REQUEST', '_ENV'];

    public static function of(ReflectionFunctionAbstract $function): string
    {
        $layout = '';
        foreach ($function->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                if ($parameter->isPassedByReference()) {
                    return $layout . '&';
                }
                break;
            }
            $layout .= $parameter->isPassedByReference() ? 'r' : 'v';
        }

        return rtrim($layout, 'v');
    }

    /**
     * @return list<string> Names of the fixed parameters.
     */
    public static function names(ReflectionFunctionAbstract $function): array
    {
        $names = [];
        foreach ($function->getParameters() as $parameter) {
            if ($parameter->isVariadic()) {
                break;
            }
            $names[] = $parameter->getName();
        }

        return $names;
    }

    public static function isValid(mixed $layout): bool
    {
        return is_string($layout) && preg_match('/\\A(?:|[vr]*r|[vr]*&)\\z/', $layout) === 1;
    }

    public static function isPrebuilt(string $layout): bool
    {
        if (!self::isValid(layout: $layout)) {
            return false;
        }

        return str_ends_with($layout, '&')
            ? strlen($layout) - 1 <= self::MAX_BEFORE_VARIADIC_REFERENCE
            : strlen($layout) <= self::MAX_REFERENCE_POSITIONS;
    }

    public static function checkedPrebuilt(string $layout): string
    {
        if (!self::isPrebuilt(layout: $layout)) {
            throw new InvalidArgumentException(message: sprintf(
                'Unsupported by-reference parameter layout "%s" for a dynamic definition: reference parameters are supported in the first %d positions, a by-reference variadic after at most %d parameters. Declare the listener with #[AsEventListener] to compile an exact adapter.',
                $layout,
                self::MAX_REFERENCE_POSITIONS,
                self::MAX_BEFORE_VARIADIC_REFERENCE,
            ));
        }

        return $layout;
    }

    /**
     * @param list<string> $names
     */
    public static function assertNames(string $layout, array $names): void
    {
        if (!self::isValid(layout: $layout) || !array_is_list($names) || count($names) < strlen(rtrim($layout, '&'))) {
            throw new InvalidArgumentException(message: 'Listener parameter names do not match the reference layout.');
        }
        foreach ($names as $name) {
            if (!is_string($name) || preg_match('/\\A[a-zA-Z_\\x80-\\xff][a-zA-Z0-9_\\x80-\\xff]*\\z/', $name) !== 1 || in_array($name, self::RESERVED, true)) {
                throw new InvalidArgumentException(message: 'Listener parameter name cannot be written into the manifest.');
            }
        }
        if (count(array_unique($names)) !== count($names)) {
            throw new InvalidArgumentException(message: 'Listener parameter names must be unique.');
        }
    }

    /**
     * Renders the factory of an exact adapter for a compiled listener.
     *
     * @param list<string> $names
     */
    public static function render(string $layout, array $names, string $indent): string
    {
        self::assertNames(layout: $layout, names: $names);

        $internal = '__bxEvents';
        while (array_filter($names, static fn (string $name): bool => str_starts_with($name, $internal)) !== []) {
            $internal .= '_';
        }
        $invocation = '$' . $internal . 'Invocation';
        $rest = '$' . $internal . 'Rest';
        $missing = '\\' . Missing::class . '::Argument';

        $parameters = [];
        $fixed = [];
        foreach ($names as $i => $name) {
            $reference = ($layout[$i] ?? 'v') === 'r' ? '&' : '';
            $parameters[] = 'mixed ' . $reference . '$' . $name . ' = ' . $missing;
            $fixed[] = $reference . '$' . $name;
        }
        $parameters[] = 'mixed ' . (str_ends_with($layout, '&') ? '&' : '') . '...' . $rest;

        $type = '\\' . Invocation::class;
        $inner = $indent . '    ';

        return implode("\n", [
            'static fn (' . $type . ' ' . $invocation . '): \\Closure => static function (' . implode(', ', $parameters) . ') use (' . $invocation . '): mixed {',
            $inner . 'return ' . $invocation . '->forward(fixed: [' . implode(', ', $fixed) . '], rest: ' . $rest . ', names: [' . implode(', ', array_map(static fn (string $name): string => var_export($name, true), $names)) . ']);',
            $indent . '}',
        ]);
    }

    public static function adapt(Invocation $invocation, string $layout): Closure
    {
        return match ($layout) {
            '' => static fn (mixed ...$arguments): mixed => $invocation->invoke(arguments: $arguments),
            'r' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0], rest: $__bxEventsRest);
            },
            'vr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1], rest: $__bxEventsRest);
            },
            'rr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1], rest: $__bxEventsRest);
            },
            'vvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'rvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'vrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'rrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'vvvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rvvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'vrvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rrvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'vvrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rvrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'vrrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rrrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'vvvvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rvvvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vrvvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rrvvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vvrvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rvrvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vrrvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rrrvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vvvrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rvvrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vrvrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rrvrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vvrrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rvrrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vrrrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'rrrrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4], rest: $__bxEventsRest);
            },
            'vvvvvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvvvvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrvvvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrvvvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vvrvvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvrvvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrrvvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrrvvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vvvrvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvvrvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrvrvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrvrvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vvrrvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvrrvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrrrvr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrrrvr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed $__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3, $__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vvvvrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvvvrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrvvrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrvvrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vvrvrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvrvrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrrvrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrrvrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vvvrrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvvrrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrvrrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrvrrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vvrrrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rvrrrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'vrrrrr' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            'rrrrrr' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &$__bxEvents4 = Missing::Argument, mixed &$__bxEvents5 = Missing::Argument, mixed ...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3, &$__bxEvents4, &$__bxEvents5], rest: $__bxEventsRest);
            },
            '&' => static function (mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [], rest: $__bxEventsRest);
            },
            'v&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0], rest: $__bxEventsRest);
            },
            'r&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0], rest: $__bxEventsRest);
            },
            'vv&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1], rest: $__bxEventsRest);
            },
            'rv&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1], rest: $__bxEventsRest);
            },
            'vr&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1], rest: $__bxEventsRest);
            },
            'rr&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1], rest: $__bxEventsRest);
            },
            'vvv&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2], rest: $__bxEventsRest);
            },
            'rvv&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2], rest: $__bxEventsRest);
            },
            'vrv&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2], rest: $__bxEventsRest);
            },
            'rrv&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2], rest: $__bxEventsRest);
            },
            'vvr&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'rvr&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'vrr&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'rrr&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2], rest: $__bxEventsRest);
            },
            'vvvv&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'rvvv&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'vrvv&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'rrvv&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'vvrv&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'rvrv&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'vrrv&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'rrrv&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed $__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, $__bxEvents3], rest: $__bxEventsRest);
            },
            'vvvr&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rvvr&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'vrvr&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rrvr&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed $__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, $__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'vvrr&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rvrr&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed $__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, $__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'vrrr&' => static function (mixed $__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            'rrrr&' => static function (mixed &$__bxEvents0 = Missing::Argument, mixed &$__bxEvents1 = Missing::Argument, mixed &$__bxEvents2 = Missing::Argument, mixed &$__bxEvents3 = Missing::Argument, mixed &...$__bxEventsRest) use ($invocation): mixed {
                return $invocation->forward(fixed: [&$__bxEvents0, &$__bxEvents1, &$__bxEvents2, &$__bxEvents3], rest: $__bxEventsRest);
            },
            default => throw new InvalidArgumentException(message: sprintf('Unsupported by-reference parameter layout "%s".', $layout)),
        };
    }
}
