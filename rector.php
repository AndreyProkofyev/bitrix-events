<?php

declare(strict_types=1);

use Rector\Config\RectorConfig;
use Rector\ValueObject\PhpVersion;

return RectorConfig::configure()
    ->withPaths([
        __DIR__ . '/src',
        __DIR__ . '/tests',
        __DIR__ . '/examples',
        __DIR__ . '/bin/bitrix-events',
    ])
    ->withSkip([__DIR__ . '/examples/storefront/local/var'])
    ->withPhpSets(php83: true)
    ->withPhpVersion(PhpVersion::PHP_83);
