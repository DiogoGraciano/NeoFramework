<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

/**
 * Abstração mínima sobre um canal AMQP para declaração de topologia e mensageria.
 */
interface AmqpChannelInterface
{
    public function declareExchange(string $name, string $type = 'direct', bool $durable = true): void;

    /**
     * @param array<string, mixed> $arguments
     */
    public function declareQueue(string $name, bool $durable = true, array $arguments = []): void;

    public function bindQueue(string $queue, string $exchange, string $routingKey): void;

    public function publish(string $exchange, string $routingKey, AmqpMessage $message): void;

    public function get(string $queue, bool $autoAck = false): ?AmqpMessage;

    public function ack(string $deliveryTag): void;

    public function nack(string $deliveryTag, bool $requeue = false): void;

    public function purge(string $queue): int;

    public function messageCount(string $queue): int;

    /**
     * Inspeção não destrutiva de mensagens pendentes na fila, quando suportada.
     *
     * @return list<AmqpMessage>
     */
    public function peek(string $queue, int $limit = 10): array;
}
