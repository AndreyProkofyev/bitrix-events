<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Internal;

use ReflectionClass;
use ReflectionMethod;
use RuntimeException;

/**
 * Finds the methods of a class whose implementation is a renamed trait method.
 *
 * The origin of each method is resolved from the composition of the class: methods declared
 * in a body, aliases and "insteadof" exclusions. Source lines are not compared, because a
 * method of the class and a method of a trait may share one line.
 *
 * @internal
 *
 * @phpstan-import-type Declaration from SourceScanner
 */
final class TraitAliases
{
    /** @var array<string, Declaration> */
    private array $declarations;

    /** @var array<string, array<string, true>> */
    private array $resolved = [];

    /**
     * @param array<string, Declaration> $declarations Declarations keyed by lowercase name.
     */
    public function __construct(array $declarations, private readonly SourceScanner $scanner)
    {
        $this->declarations = $declarations;
    }

    /**
     * @param ReflectionClass<object> $class
     * @return array<string, true> Lowercase names of aliased methods.
     */
    public function of(ReflectionClass $class): array
    {
        $key = strtolower($class->getName());
        if (isset($this->resolved[$key])) {
            return $this->resolved[$key];
        }
        if (!self::hasAliases(class: $class)) {
            return $this->resolved[$key] = [];
        }

        $declaration = $this->declaration(class: $class);
        $excluded = array_fill_keys($declaration['excluded'], true);

        /** @var array<string, list<array{0: ReflectionMethod, 1: bool}>> $sources */
        $sources = [];
        foreach ($class->getTraits() as $trait) {
            $inner = $this->of(class: $trait);
            $owner = strtolower($trait->getName());
            foreach ($trait->getMethods() as $method) {
                $name = strtolower($method->getName());
                if (!isset($excluded[$owner . '::' . $name])) {
                    $sources[$name][] = [$method, isset($inner[$name])];
                }
            }
        }

        $aliases = [];
        foreach ($sources as $name => $candidates) {
            if (self::isAliased(class: $class, declaration: $declaration, name: $name, candidates: $candidates)) {
                $aliases[$name] = true;
            }
        }

        foreach ($class->getTraitAliases() as $alias => $target) {
            [, $method] = explode('::', $target, 2);
            $name = strtolower($alias);
            # "handle as handle" keeps the original method.
            if ($name !== strtolower($method)) {
                $aliases[$name] = true;
            }
        }

        foreach ($declaration['methods'] as $name) {
            unset($aliases[$name]);
        }

        return $this->resolved[$key] = $aliases;
    }

    /**
     * @param ReflectionClass<object> $class
     */
    private static function hasAliases(ReflectionClass $class): bool
    {
        if ($class->getTraitAliases() !== []) {
            return true;
        }
        foreach ($class->getTraits() as $trait) {
            if (self::hasAliases(class: $trait)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param ReflectionClass<object> $class
     * @param Declaration $declaration
     * @param non-empty-list<array{0: ReflectionMethod, 1: bool}> $candidates
     */
    private static function isAliased(ReflectionClass $class, array $declaration, string $name, array $candidates): bool
    {
        $concrete = array_values(array_filter($candidates, static fn (array $candidate): bool => !$candidate[0]->isAbstract()));
        $candidates = $concrete === [] ? $candidates : $concrete;
        $flags = array_unique(array_column($candidates, 1));
        if (count($flags) === 1) {
            return $candidates[0][1];
        }

        # Several concrete sources remain only when the class itself overrides the method or aliases it.
        if (in_array($name, $declaration['methods'], true) || in_array($name, array_map(strtolower(...), array_keys($class->getTraitAliases())), true)) {
            return false;
        }

        throw new RuntimeException(message: sprintf('Cannot determine the origin of %s::%s().', $class->getName(), $name));
    }

    /**
     * @param ReflectionClass<object> $class
     * @return Declaration
     */
    private function declaration(ReflectionClass $class): array
    {
        $key = strtolower($class->getName());
        $file = $class->getFileName();
        $known = $this->declarations[$key] ?? null;
        if ($known !== null && $file !== false && realpath($file) === $known['file']) {
            return $known;
        }

        $contents = $file !== false && is_file($file) && is_readable($file) ? @file_get_contents($file) : false;
        if ($file === false || $contents === false) {
            throw new RuntimeException(message: sprintf('Cannot read the source of %s to resolve its trait aliases.', $class->getName()));
        }
        foreach ($this->scanner->scan(file: realpath($file) ?: $file, contents: $contents) as $declaration) {
            $this->declarations[strtolower($declaration['name'])] ??= $declaration;
        }

        return $this->declarations[$key] ?? throw new RuntimeException(
            message: sprintf('Cannot find the declaration of %s to resolve its trait aliases.', $class->getName()),
        );
    }
}
