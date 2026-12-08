<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Testing;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Core\Support\Id;
use NeoFramework\Webhooks\Exceptions\WebhookException;
use NeoFramework\Webhooks\Outgoing\WebhookDelivery;
use NeoFramework\Webhooks\Outgoing\WebhookDispatcherInterface;
use NeoFramework\Webhooks\Outgoing\WebhookSubscription;
use PHPUnit\Framework\Assert;

final class FakeWebhookDispatcher implements WebhookDispatcherInterface
{
    /** @var list<array{subscription: WebhookSubscription, event: string, payload: array<array-key, mixed>, delivery: WebhookDelivery}> */
    private array $recorded = [];

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    public function dispatch(WebhookSubscription $subscription, string $event, array $payload): WebhookDelivery
    {
        if ($event === '') {
            throw new InvalidArgumentException('Webhook event name cannot be empty.');
        }

        if (!$subscription->active) {
            throw new WebhookException("Webhook subscription '{$subscription->id}' is inactive.");
        }

        if (!$subscription->subscribesTo($event)) {
            throw new WebhookException("Webhook subscription '{$subscription->id}' does not subscribe to event '{$event}'.");
        }

        $delivery = new WebhookDelivery(
            id: Id::randomHex(16),
            subscriptionId: $subscription->id,
            event: $event,
            url: $subscription->url,
            attempt: 1,
            statusCode: 200,
            responseBody: null,
            succeeded: true,
            error: null,
            deliveredAt: $this->clock->now(),
        );

        $this->recorded[] = [
            'subscription' => $subscription,
            'event' => $event,
            'payload' => $payload,
            'delivery' => $delivery,
        ];

        return $delivery;
    }

    /**
     * @param (callable(array<array-key, mixed>, WebhookSubscription, WebhookDelivery): bool)|null $filter
     */
    public function assertDispatched(string $event, ?callable $filter = null): void
    {
        foreach ($this->recorded as $entry) {
            if ($entry['event'] !== $event) {
                continue;
            }
            if ($filter === null || $filter($entry['payload'], $entry['subscription'], $entry['delivery'])) {
                return;
            }
        }

        Assert::fail("Webhook event '{$event}' was not dispatched" . ($filter === null ? '.' : ' with the expected payload.'));
    }

    /**
     * @param (callable(array<array-key, mixed>, WebhookSubscription, WebhookDelivery): bool)|null $filter
     */
    public function assertDispatchedTo(
        WebhookSubscription|string $target,
        ?string $event = null,
        ?callable $filter = null,
    ): void {
        foreach ($this->recorded as $entry) {
            $matchesTarget = $target instanceof WebhookSubscription
                ? $entry['subscription']->id === $target->id
                : ($entry['subscription']->id === $target || $entry['subscription']->url === $target);

            if (!$matchesTarget) {
                continue;
            }

            if ($event !== null && $entry['event'] !== $event) {
                continue;
            }

            if ($filter === null || $filter($entry['payload'], $entry['subscription'], $entry['delivery'])) {
                return;
            }
        }

        $targetLabel = $target instanceof WebhookSubscription ? $target->id : $target;
        Assert::fail("No matching webhook was dispatched to '{$targetLabel}'.");
    }

    public function assertDispatchedTimes(string $event, int $times): void
    {
        $actual = count(array_filter(
            $this->recorded,
            static fn (array $entry): bool => $entry['event'] === $event,
        ));

        Assert::assertSame($times, $actual, "Expected webhook '{$event}' to be dispatched {$times} time(s), got {$actual}.");
    }

    public function assertNotDispatched(string $event): void
    {
        $this->assertDispatchedTimes($event, 0);
    }

    public function assertNothingDispatched(): void
    {
        Assert::assertCount(0, $this->recorded, 'Expected no webhooks to be dispatched.');
    }

    /**
     * @return list<WebhookDelivery>
     */
    public function deliveries(): array
    {
        return array_map(
            static fn (array $entry): WebhookDelivery => $entry['delivery'],
            $this->recorded,
        );
    }

    /**
     * @return list<array{subscription: WebhookSubscription, event: string, payload: array<array-key, mixed>, delivery: WebhookDelivery}>
     */
    public function recorded(): array
    {
        return $this->recorded;
    }

    public function reset(): void
    {
        $this->recorded = [];
    }
}
