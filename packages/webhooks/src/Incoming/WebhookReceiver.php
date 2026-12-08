<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Incoming;

use InvalidArgumentException;
use JsonException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Webhooks\Events\WebhookReceived;
use NeoFramework\Webhooks\Exceptions\ReplayDetectedException;
use NeoFramework\Webhooks\Exceptions\WebhookException;
use NeoFramework\Webhooks\Jobs\ProcessWebhookJob;
use Psr\EventDispatcher\EventDispatcherInterface;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

final readonly class WebhookReceiver
{
    public function __construct(
        private SignatureVerifierInterface $verifier,
        private ?ReplayGuardInterface $replayGuard = null,
        private ?EventDispatcherInterface $dispatcher = null,
        private ?Client $queue = null,
        private string $source = 'webhook',
        private string $queueName = 'default',
        private string $deliveryIdHeader = 'X-Webhook-Id',
        private string $eventHeader = 'X-Webhook-Event',
        private int $replayTtlSeconds = 3600,
        private bool $queueOnly = false,
        private ClockInterface $clock = new SystemClock(),
    ) {
        if ($this->source === '') {
            throw new InvalidArgumentException('Webhook source cannot be empty.');
        }

        if ($this->queueName === '') {
            throw new InvalidArgumentException('Webhook queue name cannot be empty.');
        }

        if ($this->deliveryIdHeader === '') {
            throw new InvalidArgumentException('Delivery ID header name cannot be empty.');
        }

        if ($this->eventHeader === '') {
            throw new InvalidArgumentException('Event header name cannot be empty.');
        }

        if ($this->replayTtlSeconds < 1) {
            throw new InvalidArgumentException('Replay guard TTL must be at least 1 second.');
        }

        if ($this->queueOnly && $this->queue === null) {
            throw new InvalidArgumentException('Cannot enable queueOnly mode without a queue client.');
        }
    }

    public function receive(
        ServerRequestInterface $request,
        #[SensitiveParameter] string $secret,
        ?string $rawBody = null,
    ): IncomingWebhook {
        if ($rawBody === null) {
            $body = $request->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $rawBody = (string) $body;
            if ($body->isSeekable()) {
                $body->rewind();
            }
        }

        $this->verifier->verify($request, $rawBody, $secret);
        $payload = $this->decodePayload($rawBody);
        $deliveryId = $this->resolveDeliveryId($request, $payload, $rawBody);

        if ($this->replayGuard !== null && !$this->replayGuard->claim($deliveryId, $this->replayTtlSeconds)) {
            throw new ReplayDetectedException(
                message: "Duplicate webhook delivery '{$deliveryId}' detected.",
                deliveryId: $deliveryId,
            );
        }

        $webhook = new IncomingWebhook(
            id: $deliveryId,
            source: $this->source,
            event: $this->resolveEvent($request, $payload),
            payload: $payload,
            rawBody: $rawBody,
            headers: $request->getHeaders(),
            receivedAt: $this->clock->now(),
        );

        if ($this->dispatcher !== null && (!$this->queueOnly || $this->queue === null)) {
            $this->dispatcher->dispatch(new WebhookReceived($webhook));
        }

        if ($this->queue !== null) {
            $job = new JobEntity(ProcessWebhookJob::class, ['webhook' => $webhook->toArray()]);
            if (!$this->queue->enqueue($job, $this->queueName)) {
                throw new WebhookException("Failed to enqueue ProcessWebhookJob for delivery '{$deliveryId}'.");
            }
        }

        return $webhook;
    }

    /**
     * @return array<array-key, mixed>
     */
    private function decodePayload(string $rawBody): array
    {
        if (trim($rawBody) === '') {
            throw new WebhookException('Webhook payload cannot be empty.');
        }

        try {
            $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new WebhookException('Invalid JSON webhook payload: ' . $exception->getMessage(), 0, $exception);
        }

        if (!is_array($decoded)) {
            throw new WebhookException('Webhook JSON payload must decode to an object or array.');
        }

        return $decoded;
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function resolveDeliveryId(ServerRequestInterface $request, array $payload, string $rawBody): string
    {
        foreach ([$this->deliveryIdHeader, 'X-GitHub-Delivery'] as $header) {
            $candidate = trim($request->getHeaderLine($header));
            if ($candidate !== '') {
                return $candidate;
            }
        }

        $payloadId = $payload['id'] ?? null;
        if (is_string($payloadId) && trim($payloadId) !== '') {
            return trim($payloadId);
        }

        if (is_int($payloadId)) {
            return (string) $payloadId;
        }

        return hash('sha256', $rawBody);
    }

    /**
     * @param array<array-key, mixed> $payload
     */
    private function resolveEvent(ServerRequestInterface $request, array $payload): string
    {
        foreach ([$this->eventHeader, 'X-GitHub-Event'] as $header) {
            $candidate = trim($request->getHeaderLine($header));
            if ($candidate !== '') {
                return $candidate;
            }
        }

        foreach (['event', 'type'] as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) && trim($value) !== '') {
                return trim($value);
            }
        }

        return 'webhook.received';
    }
}
