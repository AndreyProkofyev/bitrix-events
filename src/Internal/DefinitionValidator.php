<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Internal;

use Closure;
use InvalidArgumentException;
use Proand\Bitrix\Events\EventContext;

/**
 * Strict structural validation of compiled manifest entries and of extraDefinitions.
 *
 * Diagnostics name the source, the index and the field only; values are never echoed.
 *
 * @internal
 *
 * @phpstan-type Definition array{
 *     source: string,
 *     index: int,
 *     module: string,
 *     event: string,
 *     sort: int,
 *     compatible: bool,
 *     contexts: list<string>,
 *     callback: mixed,
 *     class: class-string|null,
 *     method: string|null,
 *     static: bool|null,
 *     references: string|null,
 *     adapter: Closure|null
 * }
 */
final class DefinitionValidator
{
    public const int SCHEMA = 2;

    private const string IDENTIFIER = '[a-zA-Z_\x80-\xff][a-zA-Z0-9_\x80-\xff]*';

    public const array MANIFEST_FIELDS = ['module', 'event', 'class', 'method', 'static', 'sort', 'compatible', 'contexts', 'references'];

    private const array EXTRA_FIELDS = ['module', 'event', 'callback', 'class', 'method', 'static', 'sort', 'compatible', 'contexts'];

    /**
     * @return list<Definition>
     */
    public static function manifest(mixed $data): array
    {
        if (!is_array($data) || array_keys($data) !== ['schema', 'listeners'] || $data['schema'] !== self::SCHEMA || !is_array($data['listeners'])) {
            throw new InvalidArgumentException(message: sprintf(
                'manifest: unsupported format, schema %d expected. Rebuild the manifest.',
                self::SCHEMA,
            ));
        }
        if (!array_is_list($data['listeners'])) {
            throw new InvalidArgumentException(message: 'manifest.listeners: expected a list of definitions.');
        }

        $definitions = [];
        foreach ($data['listeners'] as $index => $entry) {
            $entry = self::entry(source: 'manifest', index: $index, entry: $entry, allowed: [...self::MANIFEST_FIELDS, 'adapter']);
            foreach (self::MANIFEST_FIELDS as $field) {
                if (!array_key_exists($field, $entry)) {
                    throw self::error(source: 'manifest', index: $index, field: $field, problem: 'is required');
                }
            }
            if (!Signature::isValid(layout: $entry['references'])) {
                throw self::error(source: 'manifest', index: $index, field: 'references', problem: 'is not a supported parameter layout');
            }

            $adapter = $entry['adapter'] ?? null;
            if ($entry['references'] === '' ? array_key_exists('adapter', $entry) : !$adapter instanceof Closure) {
                throw self::error(source: 'manifest', index: $index, field: 'adapter', problem: 'must be the compiled adapter of a listener with reference parameters');
            }

            $definitions[] = self::normalize(source: 'manifest', index: $index, entry: $entry, allowEnum: false)
                + self::target(source: 'manifest', index: $index, entry: $entry)
                + ['adapter' => $adapter instanceof Closure ? $adapter : null];
        }

        return $definitions;
    }

    /**
     * @param array<array-key, mixed> $extraDefinitions
     * @return list<Definition>
     */
    public static function extras(array $extraDefinitions): array
    {
        if (!array_is_list($extraDefinitions)) {
            throw new InvalidArgumentException(message: 'extraDefinitions: expected a list of definitions.');
        }

        $definitions = [];
        foreach ($extraDefinitions as $index => $entry) {
            $source = 'extraDefinitions';
            $entry = self::entry(source: $source, index: $index, entry: $entry, allowed: self::EXTRA_FIELDS);
            foreach (['module', 'event'] as $field) {
                if (!array_key_exists($field, $entry)) {
                    throw self::error(source: $source, index: $index, field: $field, problem: 'is required');
                }
            }

            $hasCallback = array_key_exists('callback', $entry);
            $hasMethod = array_key_exists('class', $entry) || array_key_exists('method', $entry) || array_key_exists('static', $entry);
            if ($hasCallback === $hasMethod) {
                throw self::error(source: $source, index: $index, field: 'callback', problem: 'exactly one target is required: callback or class with method');
            }

            $entry += ['sort' => 100, 'compatible' => true, 'contexts' => EventContext::all()];
            $common = self::normalize(source: $source, index: $index, entry: $entry, allowEnum: true);

            if ($hasCallback) {
                $callback = $entry['callback'];
                if (!self::isCallbackShape(callback: $callback)) {
                    throw self::error(source: $source, index: $index, field: 'callback', problem: 'must be callable');
                }
                $definitions[] = $common + ['callback' => $callback, 'class' => null, 'method' => null, 'static' => null, 'references' => null, 'adapter' => null];
                continue;
            }

            foreach (['class', 'method'] as $field) {
                if (!array_key_exists($field, $entry)) {
                    throw self::error(source: $source, index: $index, field: $field, problem: 'is required');
                }
            }
            $definitions[] = $common + self::target(source: $source, index: $index, entry: $entry) + ['adapter' => null];
        }

        return $definitions;
    }

    public static function error(string $source, int $index, string $field, string $problem): InvalidArgumentException
    {
        return new InvalidArgumentException(message: sprintf('%s[%d].%s: %s.', $source, $index, $field, $problem));
    }

    /**
     * Checks the shape of a callback without autoloading classes of inactive contexts.
     */
    private static function isCallbackShape(mixed $callback): bool
    {
        if ($callback instanceof Closure) {
            return true;
        }
        if (is_object($callback)) {
            return is_callable($callback);
        }
        if (is_string($callback)) {
            $parts = explode('::', $callback, 2);
            if (count($parts) === 1) {
                return self::isClassName(name: $callback);
            }

            return self::isStaticShape(class: $parts[0], method: $parts[1]);
        }
        if (!is_array($callback) || count($callback) !== 2 || !isset($callback[0], $callback[1]) || !self::isMethodName(name: $callback[1])) {
            return false;
        }
        if (is_object($callback[0])) {
            return is_callable([$callback[0], $callback[1]]);
        }

        return self::isStaticShape(class: $callback[0], method: $callback[1]);
    }

    private static function isStaticShape(mixed $class, mixed $method): bool
    {
        if (!is_string($class) || !is_string($method) || !self::isClassName(name: $class) || !self::isMethodName(name: $method)) {
            return false;
        }
        if (!class_exists($class, false) && !interface_exists($class, false) && !trait_exists($class, false)) {
            return true;
        }

        return is_callable([$class, $method]);
    }

    private static function isClassName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\\A\\\\?(?:' . self::IDENTIFIER . '\\\\)*' . self::IDENTIFIER . '\\z/', $name) === 1;
    }

    private static function isMethodName(mixed $name): bool
    {
        return is_string($name) && preg_match('/\\A' . self::IDENTIFIER . '\\z/', $name) === 1;
    }

    /**
     * @param list<string> $allowed
     * @return array<array-key, mixed>
     */
    private static function entry(string $source, int $index, mixed $entry, array $allowed): array
    {
        if (!is_array($entry)) {
            throw new InvalidArgumentException(message: sprintf('%s[%d]: expected an array of fields.', $source, $index));
        }
        foreach (array_keys($entry) as $field) {
            if (!in_array($field, $allowed, true)) {
                throw self::error(source: $source, index: $index, field: (string) $field, problem: 'is not a supported field');
            }
        }

        return $entry;
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return array{source: string, index: int, module: string, event: string, sort: int, compatible: bool, contexts: list<string>}
     */
    private static function normalize(string $source, int $index, array $entry, bool $allowEnum): array
    {
        $names = [];
        foreach (['module', 'event'] as $field) {
            $value = $entry[$field];
            if (!is_string($value) || trim($value) === '') {
                throw self::error(source: $source, index: $index, field: $field, problem: 'must be a non-empty string');
            }
            $names[$field] = trim($value);
        }
        if (!is_int($entry['sort'])) {
            throw self::error(source: $source, index: $index, field: 'sort', problem: 'must be an int');
        }
        if (!is_bool($entry['compatible'])) {
            throw self::error(source: $source, index: $index, field: 'compatible', problem: 'must be a bool');
        }

        $contexts = $entry['contexts'];
        if (!is_array($contexts) || $contexts === [] || !array_is_list($contexts)) {
            throw self::error(source: $source, index: $index, field: 'contexts', problem: 'must be a non-empty list of EventContext values');
        }
        $normalized = [];
        foreach ($contexts as $context) {
            $resolved = match (true) {
                $allowEnum && $context instanceof EventContext => $context,
                is_string($context) => EventContext::tryFrom(value: $context),
                default => null,
            };
            if ($resolved === null) {
                throw self::error(source: $source, index: $index, field: 'contexts', problem: 'contains an unknown EventContext value');
            }
            $normalized[$resolved->value] = $resolved->value;
        }

        return [
            'source' => $source,
            'index' => $index,
            'module' => $names['module'],
            'event' => $names['event'],
            'sort' => $entry['sort'],
            'compatible' => $entry['compatible'],
            'contexts' => array_values($normalized),
        ];
    }

    /**
     * @param array<array-key, mixed> $entry
     * @return array{callback: null, class: class-string, method: string, static: bool|null, references: string|null}
     */
    private static function target(string $source, int $index, array $entry): array
    {
        if (!self::isClassName(name: $entry['class'])) {
            throw self::error(source: $source, index: $index, field: 'class', problem: 'must be a class name');
        }
        if (!self::isMethodName(name: $entry['method'])) {
            throw self::error(source: $source, index: $index, field: 'method', problem: 'must be a method name');
        }
        if (array_key_exists('static', $entry) && !is_bool($entry['static'])) {
            throw self::error(source: $source, index: $index, field: 'static', problem: 'must be a bool');
        }

        /** @var class-string $class */
        $class = ltrim($entry['class'], '\\');

        return [
            'callback' => null,
            'class' => $class,
            'method' => $entry['method'],
            'static' => $entry['static'] ?? null,
            'references' => $entry['references'] ?? null,
        ];
    }
}
