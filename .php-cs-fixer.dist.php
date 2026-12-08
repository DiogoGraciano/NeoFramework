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
            __DIR__ . '/packages/broadcast/src',
            __DIR__ . '/packages/broadcast/tests',
            __DIR__ . '/packages/clamav/src',
            __DIR__ . '/packages/clamav/tests',
            __DIR__ . '/packages/core/src',
            __DIR__ . '/packages/core/tests',
            __DIR__ . '/packages/core/bin',
            __DIR__ . '/packages/features/src',
            __DIR__ . '/packages/features/tests',
            __DIR__ . '/packages/http-client/src',
            __DIR__ . '/packages/http-client/tests',
            __DIR__ . '/packages/i18n/src',
            __DIR__ . '/packages/i18n/tests',
            __DIR__ . '/packages/image/src',
            __DIR__ . '/packages/image-imagick/src',
            __DIR__ . '/packages/image-imagick/tests',
            __DIR__ . '/packages/inertia/src',
            __DIR__ . '/packages/inertia/tests',
            __DIR__ . '/packages/inspector/src',
            __DIR__ . '/packages/inspector/tests',
            __DIR__ . '/packages/lock/src',
            __DIR__ . '/packages/lock/tests',
            __DIR__ . '/packages/mailer-transports/src',
            __DIR__ . '/packages/mailer-transports/tests',
            __DIR__ . '/packages/notifications/src',
            __DIR__ . '/packages/notifications/tests',
            __DIR__ . '/packages/oauth/src',
            __DIR__ . '/packages/oauth/tests',
            __DIR__ . '/packages/opentelemetry/src',
            __DIR__ . '/packages/queue-amqp/src',
            __DIR__ . '/packages/queue-amqp/tests',
            __DIR__ . '/packages/queue-database/src',
            __DIR__ . '/packages/queue-database/tests',
            __DIR__ . '/packages/queue-sqs/src',
            __DIR__ . '/packages/queue-sqs/tests',
            __DIR__ . '/packages/roadrunner/src',
            __DIR__ . '/packages/search/src',
            __DIR__ . '/packages/search/tests',
            __DIR__ . '/packages/serializer/src',
            __DIR__ . '/packages/serializer/tests',
            __DIR__ . '/packages/tinker/src',
            __DIR__ . '/packages/tinker/tests',
            __DIR__ . '/packages/webhooks/src',
            __DIR__ . '/packages/webhooks/tests',
            __DIR__ . '/packages/workflow/src',
            __DIR__ . '/packages/workflow/tests',
        ])
        ->name('*.php')
        ->name('neof')
        ->notPath('Jobs_Test')
        ->exclude('runtime/Cache')
        ->exclude('runtime/Logs')
);
