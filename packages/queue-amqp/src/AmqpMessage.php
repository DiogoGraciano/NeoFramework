<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

/**
 * Envelope imutável de mensagem AMQP trafegada pelo canal.
 */
final readonly class AmqpMessage
{
    /**
     * @param array<string, mixed> $headers
     */
    public function __construct(
        public string $body,
        public string $deliveryTag = '',
        public array $headers = [],
        public ?int $expirationMs = null,
        public string $routingKey = '',
    ) {
    }

    public function withDeliveryTag(string $deliveryTag): self
    {
        return new self(
            body: $this->body,
            deliveryTag: $deliveryTag,
            headers: $this->headers,
            expirationMs: $this->expirationMs,
            routingKey: $this->routingKey,
        );
    }
}
