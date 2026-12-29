<?php

declare(strict_types=1);

namespace Proand\Bitrix\Events\Tests\Fixtures;

final class PhpProcess
{
    /**
     * @param list<string> $arguments
     * @return array{code: int, output: string}
     */
    public static function run(array $arguments, ?string $cwd = null): array
    {
        $process = proc_open(
            [PHP_BINARY, ...$arguments],
            [1 => ['pipe', 'w'], 2 => ['pipe', 'w']],
            $pipes,
            $cwd,
        );
        if (!is_resource($process)) {
            throw new \RuntimeException(message: 'Cannot start PHP process.');
        }
        $output = stream_get_contents($pipes[1]) . stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);

        return ['code' => proc_close($process), 'output' => $output];
    }

    /**
     * @param list<string> $arguments
     * @return array{code: int, output: string}
     */
    public static function cli(array $arguments): array
    {
        return self::run(arguments: [dirname(__DIR__, 2) . '/bin/bitrix-events', ...$arguments]);
    }
}
