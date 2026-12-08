<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Jobs;

use Closure;
use NeoFramework\Core\Abstract\Job;
use NeoFramework\Webhooks\Events\WebhookReceived;
use NeoFramework\Webhooks\Incoming\IncomingWebhook;
use Psr\EventDispatcher\EventDispatcherInterface;

final class ProcessWebhookJob extends Job
{
    /** @var (Closure(IncomingWebhook): mixed)|null */
    private static ?Closure $handler = null;

    private static ?EventDispatcherInterface $dispatcher = null;

    /**
     * @param array<string, mixed> $webhook
     */
    public function __construct(
        public readonly array $webhook,
    ) {
    }

    /**
     * @param (callable(IncomingWebhook): mixed)|null $handler
     */
    public static function setHandler(?callable $handler): void
    {
        self::$handler = $handler !== null ? Closure::fromCallable($handler) : null;
    }

    public static function setDispatcher(?EventDispatcherInterface $dispatcher): void
    {
        self::$dispatcher = $dispatcher;
    }

    public static function reset(): void
    {
        self::$handler = null;
        self::$dispatcher = null;
    }

    public function handle(): void
    {
        $incoming = IncomingWebhook::fromArray($this->webhook);

        if (self::$handler !== null) {
            (self::$handler)($incoming);
        }

        if (self::$dispatcher !== null) {
            self::$dispatcher->dispatch(new WebhookReceived($incoming));
        }
    }
}
