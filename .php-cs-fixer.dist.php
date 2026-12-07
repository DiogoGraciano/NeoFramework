<?php
declare(strict_types=1);

/**
 * Regras de estilo do monorepo (Core e adapters oficiais).
 *
 * Mantém a mesma política estreita do Core: pega higiene objetiva (imports
 * mortos, whitespace, `array()`, `declare(strict_types=1)`) sem reformatar
 * blocos. A NeoORM possui estilo próprio e não entra neste finder.
 */
$coreConfig = require __DIR__ . '/packages/core/.php-cs-fixer.dist.php';

return $coreConfig->setFinder(
    PhpCsFixer\Finder::create()
        ->in([
            __DIR__ . '/packages/core/src',
            __DIR__ . '/packages/core/tests',
            __DIR__ . '/packages/core/bin',
            __DIR__ . '/packages/roadrunner/src',
            __DIR__ . '/packages/opentelemetry/src',
            __DIR__ . '/packages/image/src',
            __DIR__ . '/packages/br-support/src',
        ])
        ->name('*.php')
        ->name('neof')
        ->notPath('Jobs_Test')
        ->exclude('runtime/Cache')
        ->exclude('runtime/Logs')
);
