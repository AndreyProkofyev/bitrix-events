<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Internal;

use InvalidArgumentException;
use PhpToken;
use Proand\Bitrix\Events\AsEventListener;
use RuntimeException;

/**
 * Token-level scan of a PHP source file for named declarations, trait uses and
 * mentions of #[AsEventListener] inside attribute groups. Comments never affect the result.
 *
 * @internal
 *
 * @phpstan-type Declaration array{name: string, kind: 'class'|'trait'|'enum'|'interface', file: string, attributed: bool, traits: list<string>, methods: list<string>, excluded: list<string>}
 */
final class SourceScanner
{
    /**
     * @return list<Declaration>
     */
    public function scan(string $file, string $contents): array
    {
        $tokens = $this->tokenize(file: $file, contents: $contents);
        $count = count($tokens);
        $namespace = '';
        /** @var array<string, string> $imports */
        $imports = [];
        $declarations = [];
        $current = null;
        $depth = 0;
        $bodyDepth = null;
        $pending = false;
        $attributes = false;

        for ($i = 0; $i < $count; $i++) {
            $token = $tokens[$i];
            $id = $token->id;

            if ($id === T_ATTRIBUTE) {
                $end = self::closing(tokens: $tokens, start: $i, open: ord('['), close: ord(']'));
                $found = $this->mentionsListener(tokens: $tokens, start: $i + 1, end: $end, namespace: $namespace, imports: $imports);
                if ($found && $current !== null) {
                    $declarations[$current]['attributed'] = true;
                } elseif ($found) {
                    $attributes = true;
                }
                $i = $end;
                continue;
            }

            if ($attributes && ($id === T_FUNCTION || $id === T_FN || $id === T_CONST)) {
                throw self::unsupported(file: $file, line: $token->line, what: 'a function or constant');
            }
            if ($attributes && $token->id === ord(';')) {
                $attributes = false;
            }

            if ($current === null && $id === T_NAMESPACE && $depth === 0) {
                $next = $tokens[$i + 1] ?? null;
                if ($next !== null && ($next->id === ord('{') || in_array($next->id, [T_STRING, T_NAME_QUALIFIED], true))) {
                    $namespace = $next->id === ord('{') ? '' : $next->text;
                    $imports = [];
                }
                continue;
            }

            # A closure capture is "use (...)"; an import starts with a name, "function" or "const".
            if ($current === null && $id === T_USE && $depth <= 1 && self::isImport(next: $tokens[$i + 1] ?? null)) {
                $end = $i + 1;
                while ($end < $count && $tokens[$end]->id !== ord(';')) {
                    $end++;
                }
                $imports = self::imports(tokens: array_slice($tokens, $i + 1, $end - $i - 1)) + $imports;
                $i = $end;
                continue;
            }

            $kind = match ($id) {
                T_CLASS => 'class',
                T_TRAIT => 'trait',
                T_ENUM => 'enum',
                T_INTERFACE => 'interface',
                default => null,
            };
            if ($kind === 'class' && $current !== null && self::isAnonymous(tokens: $tokens, index: $i)) {
                $back = self::beforeAttributes(tokens: $tokens, index: $i);
                $end = self::closing(tokens: $tokens, start: self::bodyStart(tokens: $tokens, start: $i), open: ord('{'), close: ord('}'));
                if ($this->anonymousUsesListener(tokens: $tokens, start: $back, end: $end, namespace: $namespace, imports: $imports)) {
                    throw self::unsupported(file: $file, line: $token->line, what: 'an anonymous class');
                }
                $i = $end;
                continue;
            }
            if ($kind !== null && !$pending && $current === null) {
                $previous = $tokens[$i - 1] ?? null;
                if ($previous !== null && $previous->id === T_DOUBLE_COLON) {
                    continue;
                }
                $back = $i - 1;
                while ($back >= 0 && ($tokens[$back]->id === T_READONLY || $tokens[$back]->id === ord(']'))) {
                    $back = $tokens[$back]->id === ord(']') ? self::opening(tokens: $tokens, start: $back) - 1 : $back - 1;
                }
                if ($back >= 0 && $tokens[$back]->id === T_NEW) {
                    $end = self::closing(tokens: $tokens, start: self::bodyStart(tokens: $tokens, start: $i), open: ord('{'), close: ord('}'));
                    if ($attributes || $this->anonymousUsesListener(tokens: $tokens, start: $i, end: $end, namespace: $namespace, imports: $imports)) {
                        throw self::unsupported(file: $file, line: $token->line, what: 'an anonymous class');
                    }
                    $i = $end;
                    continue;
                }
                $name = $tokens[$i + 1];
                $declarations[] = [
                    'name' => self::qualify(namespace: $namespace, name: $name->text),
                    'kind' => $kind,
                    'file' => $file,
                    'attributed' => $attributes,
                    'traits' => [],
                    'methods' => [],
                    'excluded' => [],
                ];
                $attributes = false;
                $pending = true;
                continue;
            }

            if ($pending && $token->id === ord('{')) {
                $pending = false;
                $current = count($declarations) - 1;
                $depth++;
                $bodyDepth = $depth;
                continue;
            }

            if ($current !== null && $id === T_FUNCTION && $depth === $bodyDepth) {
                $method = self::methodName(tokens: $tokens, index: $i);
                if ($method !== null) {
                    $declarations[$current]['methods'][] = strtolower($method);
                }
                continue;
            }

            if ($current !== null && $id === T_USE && $depth === $bodyDepth && ($tokens[$i + 1] ?? null)?->id !== ord('(')) {
                $end = $i + 1;
                $names = '';
                while ($end < $count && $tokens[$end]->id !== ord(';') && $tokens[$end]->id !== ord('{')) {
                    $names .= $tokens[$end]->text;
                    $end++;
                }
                foreach (explode(',', rtrim($names, ',')) as $trait) {
                    $declarations[$current]['traits'][] = self::resolve(name: $trait, namespace: $namespace, imports: $imports);
                }
                if ($tokens[$end]->id === ord('{')) {
                    $open = $end;
                    $end = self::closing(tokens: $tokens, start: $open, open: ord('{'), close: ord('}'));
                    array_push($declarations[$current]['excluded'], ...self::exclusions(
                        tokens: array_slice($tokens, $open + 1, $end - $open - 1),
                        namespace: $namespace,
                        imports: $imports,
                    ));
                }
                $i = $end;
                continue;
            }

            # Only punctuation tokens count: a brace inside an interpolated string is T_ENCAPSED_AND_WHITESPACE.
            if ($id === ord('{') || $id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES) {
                $depth++;
            } elseif ($id === ord('}')) {
                if ($current !== null && $depth === $bodyDepth) {
                    $current = null;
                    $bodyDepth = null;
                }
                $depth--;
            }
        }

        if ($depth !== 0 || $current !== null || $pending) {
            throw new RuntimeException(message: sprintf('Cannot follow the block structure of source file %s.', $file));
        }

        return $declarations;
    }

    private static function isImport(?PhpToken $next): bool
    {
        return $next !== null && in_array($next->id, [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_FUNCTION, T_CONST], true);
    }

    /**
     * Name of a method declared by the "function" keyword at $index, or null for a closure.
     *
     * @param list<PhpToken> $tokens
     */
    private static function methodName(array $tokens, int $index): ?string
    {
        $next = $index + 1;
        if (in_array($tokens[$next]->id ?? null, [T_AMPERSAND_FOLLOWED_BY_VAR_OR_VARARG, T_AMPERSAND_NOT_FOLLOWED_BY_VAR_OR_VARARG, ord('&')], true)) {
            $next++;
        }
        $name = $tokens[$next] ?? null;
        if ($name === null || $name->id !== T_STRING || ($tokens[$next + 1]->id ?? null) !== ord('(')) {
            return null;
        }

        return $name->text;
    }

    /**
     * Trait methods removed by "A::method insteadof B, C;" as lowercase "trait::method".
     *
     * @param list<PhpToken> $tokens
     * @param array<string, string> $imports
     * @return list<string>
     */
    private static function exclusions(array $tokens, string $namespace, array $imports): array
    {
        $excluded = [];
        $rule = [];
        foreach ($tokens as $token) {
            if ($token->id !== ord(';')) {
                $rule[] = $token;
                continue;
            }
            foreach ($rule as $position => $part) {
                if ($part->id !== T_INSTEADOF || $position < 1) {
                    continue;
                }
                $method = strtolower($rule[$position - 1]->text);
                foreach (array_slice($rule, $position + 1) as $trait) {
                    if ($trait->id !== ord(',')) {
                        $excluded[] = strtolower(self::resolve(name: $trait->text, namespace: $namespace, imports: $imports)) . '::' . $method;
                    }
                }
            }
            $rule = [];
        }

        return $excluded;
    }

    /**
     * @return list<PhpToken>
     */
    private function tokenize(string $file, string $contents): array
    {
        try {
            $raw = PhpToken::tokenize($contents, TOKEN_PARSE);
        } catch (\ParseError $error) {
            throw new RuntimeException(message: sprintf('Cannot parse source file %s at line %d.', $file, $error->getLine()), previous: $error);
        }

        return array_values(array_filter(
            $raw,
            static fn (PhpToken $token): bool => !$token->isIgnorable(),
        ));
    }

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, string> $imports
     */
    private function mentionsListener(array $tokens, int $start, int $end, string $namespace, array $imports): bool
    {
        $nesting = 0;
        $expectName = true;
        for ($i = $start; $i < $end; $i++) {
            $token = $tokens[$i];
            if ($expectName && $nesting === 0) {
                $name = self::resolve(name: $token->text, namespace: $namespace, imports: $imports);
                if (strcasecmp($name, AsEventListener::class) === 0) {
                    return true;
                }
                $expectName = false;
            }
            if ($token->id === ord('(') || $token->id === ord('[')) {
                $nesting++;
            } elseif ($token->id === ord(')') || $token->id === ord(']')) {
                $nesting--;
            } elseif ($token->id === ord(',') && $nesting === 0) {
                $expectName = true;
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     * @param array<string, string> $imports
     */
    private function anonymousUsesListener(array $tokens, int $start, int $end, string $namespace, array $imports): bool
    {
        for ($i = $start; $i < $end; $i++) {
            if ($tokens[$i]->id === T_ATTRIBUTE) {
                $close = self::closing(tokens: $tokens, start: $i, open: ord('['), close: ord(']'));
                if ($this->mentionsListener(tokens: $tokens, start: $i + 1, end: $close, namespace: $namespace, imports: $imports)) {
                    return true;
                }
                $i = $close;
            }
        }

        return false;
    }

    /**
     * @param list<PhpToken> $tokens
     * @return array<string, string>
     */
    private static function imports(array $tokens): array
    {
        $first = $tokens[0] ?? null;
        if ($first === null || $first->id === T_FUNCTION || $first->id === T_CONST || $first->id === ord('(')) {
            return [];
        }

        $imports = [];
        $prefix = '';
        $parts = [];
        $flush = static function () use (&$parts, &$imports, &$prefix): void {
            $names = array_values(array_filter($parts, static fn (PhpToken $t): bool => $t->id !== T_NS_SEPARATOR && $t->id !== T_AS));
            if ($names === [] || $names[0]->id === T_FUNCTION || $names[0]->id === T_CONST) {
                $parts = [];

                return;
            }
            $full = ltrim($prefix . $names[0]->text, '\\');
            $alias = isset($names[1]) ? $names[1]->text : substr(strrchr('\\' . $full, '\\') ?: '', 1);
            $imports[strtolower($alias)] = $full;
            $parts = [];
        };
        foreach ($tokens as $token) {
            if ($token->id === ord('{')) {
                $prefix = ltrim($parts[0]->text ?? '', '\\') . '\\';
                $parts = [];
            } elseif ($token->id === ord('}')) {
                $flush();
                $prefix = '';
            } elseif ($token->id === ord(',')) {
                $flush();
            } else {
                $parts[] = $token;
            }
        }
        $flush();

        return $imports;
    }

    /**
     * @param array<string, string> $imports
     */
    private static function resolve(string $name, string $namespace, array $imports): string
    {
        if (str_starts_with($name, '\\')) {
            return substr($name, 1);
        }
        if (strncasecmp($name, 'namespace\\', 10) === 0) {
            return self::qualify(namespace: $namespace, name: substr($name, 10));
        }
        [$head] = explode('\\', $name, 2);
        $key = strtolower($head);
        if (isset($imports[$key])) {
            return $imports[$key] . substr($name, strlen($head));
        }

        return self::qualify(namespace: $namespace, name: $name);
    }

    private static function qualify(string $namespace, string $name): string
    {
        return $namespace === '' ? $name : $namespace . '\\' . $name;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function bodyStart(array $tokens, int $start): int
    {
        $parentheses = 0;
        for ($i = $start, $n = count($tokens); $i < $n; $i++) {
            $id = $tokens[$i]->id;
            if ($id === ord('(')) {
                $parentheses++;
            } elseif ($id === ord(')')) {
                $parentheses--;
            } elseif ($id === ord('{') && $parentheses === 0) {
                return $i;
            }
        }

        return $start;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function closing(array $tokens, int $start, int $open, int $close): int
    {
        $level = 0;
        for ($i = $start, $n = count($tokens); $i < $n; $i++) {
            $id = $tokens[$i]->id;
            if ($id === $open || ($open === ord('[') && $id === T_ATTRIBUTE) || ($open === ord('{') && ($id === T_CURLY_OPEN || $id === T_DOLLAR_OPEN_CURLY_BRACES))) {
                $level++;
            } elseif ($id === $close && --$level === 0) {
                return $i;
            }
        }

        return $n - 1;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function opening(array $tokens, int $start): int
    {
        $level = 0;
        for ($i = $start; $i > 0; $i--) {
            $id = $tokens[$i]->id;
            if ($id === ord(']')) {
                $level++;
            } elseif (($id === ord('[') || $id === T_ATTRIBUTE) && --$level === 0) {
                return $i;
            }
        }

        return 0;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function isAnonymous(array $tokens, int $index): bool
    {
        return ($tokens[$index - 1] ?? null)?->id !== T_DOUBLE_COLON
            && ($tokens[self::beforeAttributes(tokens: $tokens, index: $index)] ?? null)?->id === T_NEW;
    }

    /**
     * @param list<PhpToken> $tokens
     */
    private static function beforeAttributes(array $tokens, int $index): int
    {
        $back = $index - 1;
        while ($back >= 0 && ($tokens[$back]->id === T_READONLY || $tokens[$back]->id === ord(']'))) {
            $back = $tokens[$back]->id === ord(']') ? self::opening(tokens: $tokens, start: $back) - 1 : $back - 1;
        }

        return max($back, 0);
    }

    private static function unsupported(string $file, int $line, string $what): InvalidArgumentException
    {
        return new InvalidArgumentException(message: sprintf('#[AsEventListener] on %s is not supported: %s:%d.', $what, $file, $line));
    }
}
