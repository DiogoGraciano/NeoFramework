<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

use Closure;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\Request;
use GuzzleHttp\RequestOptions;
use InvalidArgumentException;
use JsonException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Core\Support\Id;
use NeoFramework\Webhooks\Events\WebhookDeliveryFailed;
use NeoFramework\Webhooks\Events\WebhookDispatched;
use NeoFramework\Webhooks\Exceptions\WebhookException;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\ResponseInterface;
use Throwable;

final class WebhookDispatcher implements WebhookDispatcherInterface
{
    private readonly ClientInterface $httpClient;

    /** @var Closure(int): void */
    private readonly Closure $sleeper;

    /**
     * @param (callable(int): void)|null $sleeper
     */
    public function __construct(
        ?ClientInterface $httpClient = null,
        private readonly ?DeliveryStoreInterface $store = null,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly WebhookSigner $signer = new WebhookSigner(),
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly int $maxAttempts = 3,
        private readonly int $baseDelayMs = 100,
        private readonly float $multiplier = 2.0,
        private readonly int $maxDelayMs = 10_000,
        ?callable $sleeper = null,
    ) {
        if ($this->maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts must be at least 1.');
        }

        if ($this->baseDelayMs < 0) {
            throw new InvalidArgumentException('baseDelayMs must be non-negative.');
        }

        if ($this->multiplier < 1.0) {
            throw new InvalidArgumentException('multiplier must be at least 1.0.');
        }

        if ($this->maxDelayMs < 0) {
            throw new InvalidArgumentException('maxDelayMs must be non-negative.');
        }

        $this->httpClient = $httpClient ?? new GuzzleClient([RequestOptions::HTTP_ERRORS => false]);
        $this->sleeper = $sleeper !== null
            ? Closure::fromCallable($sleeper)
            : static function (int $ms): void {
                if ($ms > 0) {
                    usleep($ms * 1000);
                }
            };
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

        try {
            $rawBody = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new WebhookException('Failed to encode webhook payload as JSON: ' . $exception->getMessage(), 0, $exception);
        }

        $deliveryId = Id::randomHex(16);

        for ($attempt = 1; $attempt <= $this->maxAttempts; $attempt++) {
            $now = $this->clock->now();
            $signedHeaders = $this->signer->sign($rawBody, $subscription->secret, $deliveryId, $now);
            $headers = self::mergeHeaders(
                ['Content-Type' => 'application/json'],
                $subscription->headers,
                ['X-Webhook-Event' => $event],
                $signedHeaders,
            );

            $request = new Request('POST', $subscription->url, $headers, $rawBody);

            $response = null;
            $statusCode = null;
            $responseBody = null;
            $succeeded = false;
            $error = null;

            try {
                $response = $this->httpClient->sendRequest($request);
                $statusCode = $response->getStatusCode();
                $responseBody = (string) $response->getBody();
                $succeeded = $statusCode >= 200 && $statusCode < 300;
                if (!$succeeded) {
                    $error = "HTTP status {$statusCode}";
                }
            } catch (Throwable $exception) {
                $error = $exception->getMessage() !== '' ? $exception->getMessage() : $exception::class;
            }

            $delivery = new WebhookDelivery(
                id: $deliveryId,
                subscriptionId: $subscription->id,
                event: $event,
                url: $subscription->url,
                attempt: $attempt,
                statusCode: $statusCode,
                responseBody: $responseBody,
                succeeded: $succeeded,
                error: $error,
                deliveredAt: $now,
            );

            $this->store?->record($delivery);

            if ($succeeded) {
                $this->dispatcher?->dispatch(new WebhookDispatched($subscription, $delivery));

                return $delivery;
            }

            if ($attempt >= $this->maxAttempts || !$this->isRetryable($statusCode)) {
                $this->dispatcher?->dispatch(new WebhookDeliveryFailed($subscription, $delivery));

                return $delivery;
            }

            $delayMs = $this->delayForAttempt($attempt, $response);
            if ($delayMs > 0) {
                ($this->sleeper)($delayMs);
            }
        }

        throw new WebhookException('Webhook delivery failed after exhausting retry attempts.');
    }

    /**
     * @param list<WebhookSubscription> $subscriptions
     * @param array<array-key, mixed> $payload
     * @return list<WebhookDelivery>
     */
    public function dispatchToMatching(iterable $subscriptions, string $event, array $payload): array
    {
        $deliveries = [];

        foreach ($subscriptions as $subscription) {
            if ($subscription->subscribesTo($event)) {
                $deliveries[] = $this->dispatch($subscription, $event, $payload);
            }
        }

        return $deliveries;
    }

    private function isRetryable(?int $statusCode): bool
    {
        if ($statusCode === null) {
            return true;
        }

        return $statusCode === 408 || $statusCode === 429 || $statusCode >= 500;
    }

    private function delayForAttempt(int $attempt, ?ResponseInterface $response): int
    {
        if ($response !== null && $response->hasHeader('Retry-After')) {
            $retryAfter = trim($response->getHeaderLine('Retry-After'));
            if ($retryAfter !== '' && preg_match('/^\d+(?:\.\d+)?$/', $retryAfter) === 1) {
                $retryAfterMs = (int) round(((float) $retryAfter) * 1000);

                return min($this->maxDelayMs, max(0, $retryAfterMs));
            }
        }

        $rawDelay = $this->baseDelayMs * ($this->multiplier ** max(0, $attempt - 1));

        return min($this->maxDelayMs, (int) round($rawDelay));
    }

    /**
     * @param array<string, string> ...$sets
     * @return array<string, string>
     */
    private static function mergeHeaders(array ...$sets): array
    {
        $merged = [];

        foreach ($sets as $headers) {
            foreach ($headers as $name => $value) {
                $lower = strtolower($name);
                foreach (array_keys($merged) as $existing) {
                    if (strtolower($existing) === $lower) {
                        unset($merged[$existing]);
                    }
                }
                $merged[$name] = $value;
            }
        }

        return $merged;
    }
}
