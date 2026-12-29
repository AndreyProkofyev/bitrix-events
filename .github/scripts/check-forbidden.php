<?php

declare(strict_types=1);

# Token-level check of src/: no code execution, deserialization or process control,
# and exactly one file inclusion, the audited loader in src/Internal/TrustedFile.php.

$root = dirname(__DIR__, 2);
$forbidden = ['unserialize', 'eval', 'assert', 'create_function', 'exec', 'shell_exec', 'system', 'passthru', 'proc_open', 'popen'];
$inclusions = [];
$problems = [];

$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root . '/src', FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if ($file->getExtension() !== 'php') {
        continue;
    }
    $path = substr($file->getPathname(), strlen($root) + 1);
    $tokens = array_values(array_filter(PhpToken::tokenize((string) file_get_contents($file->getPathname())), static fn (PhpToken $t): bool => !$t->isIgnorable()));
    foreach ($tokens as $i => $token) {
        if (in_array($token->id, [T_INCLUDE, T_INCLUDE_ONCE, T_REQUIRE, T_REQUIRE_ONCE], true)) {
            # The whole statement, from the previous statement boundary to its semicolon.
            $start = $i;
            while ($start > 0 && !in_array($tokens[$start - 1]->id, [ord(';'), ord('{'), ord('}'), T_OPEN_TAG, T_CLOSE_TAG], true)) {
                $start--;
            }
            $end = $i;
            while ($end < count($tokens) - 1 && $tokens[$end]->id !== ord(';')) {
                $end++;
            }
            $statement = array_slice($tokens, $start, $end - $start + 1);
            $inclusions[] = $path . ':' . implode(' ', array_map(static fn (PhpToken $t): string => $t->text, $statement));
        }
        if ($token->id === T_EVAL || $token->text === '`' && $token->id === ord('`')) {
            $problems[] = $path . ':' . $token->line . ' ' . $token->text;
        }
        if (in_array($token->id, [T_STRING, T_NAME_FULLY_QUALIFIED], true) && in_array(strtolower(ltrim($token->text, '\\')), $forbidden, true) && ($tokens[$i + 1]->id ?? null) === ord('(')) {
            $previous = $tokens[$i - 1]->id ?? null;
            if (!in_array($previous, [T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_FUNCTION], true)) {
                $problems[] = $path . ':' . $token->line . ' ' . $token->text;
            }
        }
    }
}

if ($inclusions !== ['src/Internal/TrustedFile.php:return require $file ;']) {
    $problems[] = 'Unexpected file inclusions: ' . implode(', ', $inclusions);
}

if ($problems !== []) {
    fwrite(STDERR, "Forbidden constructs in src:\n" . implode("\n", $problems) . "\n");
    exit(1);
}
echo "No forbidden constructs in src.\n";
