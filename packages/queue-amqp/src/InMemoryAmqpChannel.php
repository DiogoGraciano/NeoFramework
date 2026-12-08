<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;

/**
 * Implementação determinística em memória de um canal AMQP para testes.
 *
 * Simula exchanges (direct, fanout, topic), bindings, filas, delivery tags,
 * ack/nack, dead-lettering (x-dead-letter-exchange/x-dead-letter-routing-key)
 * e expiração por TTL baseada em ClockInterface.
 */
final class InMemoryAmqpChannel implements AmqpChannelInterface
{
    private const array SUPPORTED_EXCHANGE_TYPES = ['direct', 'fanout', 'topic', 'headers'];

    /** @var array<string, array{type:string,durable:bool}> */
    private array $exchanges = [];

    /** @var array<string, array{durable:bool,arguments:array<string,mixed>,messages:list<array{message:AmqpMessage,expiresAtMs:?int}>}> */
    private array $queues = [];

    /** @var array<string, array<string, array<string, true>>> */
    private array $bindings = [];

    /** @var array<string, array{queue:string,message:AmqpMessage,expiresAtMs:?int}> */
    private array $unacked = [];

    private int $deliveryTagSequence = 0;

    public function __construct(
        private readonly ClockInterface $clock = new SystemClock(),
    ) {
    }

    public function declareExchange(string $name, string $type = 'direct', bool $durable = true): void
    {
        if ($name === '') {
            throw new AmqpException('Exchange name cannot be empty.');
        }
        if (!in_array($type, self::SUPPORTED_EXCHANGE_TYPES, true)) {
            throw new AmqpException("Unsupported AMQP exchange type '{$type}'.");
        }

        $this->exchanges[$name] = [
            'type' => $type,
            'durable' => $durable,
        ];
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function declareQueue(string $name, bool $durable = true, array $arguments = []): void
    {
        if ($name === '') {
            throw new AmqpException('Queue name cannot be empty.');
        }

        if (!isset($this->queues[$name])) {
            $this->queues[$name] = [
                'durable' => $durable,
                'arguments' => $arguments,
                'messages' => [],
            ];

            return;
        }

        $this->queues[$name]['durable'] = $durable;
        $this->queues[$name]['arguments'] = $arguments;
    }

    public function bindQueue(string $queue, string $exchange, string $routingKey): void
    {
        if (!isset($this->queues[$queue])) {
            throw new AmqpException("Queue '{$queue}' is not declared.");
        }
        if ($exchange !== '' && !isset($this->exchanges[$exchange])) {
            throw new AmqpException("Exchange '{$exchange}' is not declared.");
        }

        $this->bindings[$exchange][$routingKey][$queue] = true;
    }

    public function publish(string $exchange, string $routingKey, AmqpMessage $message): void
    {
        if ($exchange === '') {
            if (!isset($this->queues[$routingKey])) {
                throw new AmqpException("Queue '{$routingKey}' is not declared.");
            }
            $this->enqueueInQueue($routingKey, $routingKey, $message);

            return;
        }

        if (!isset($this->exchanges[$exchange])) {
            throw new AmqpException("Exchange '{$exchange}' is not declared.");
        }

        foreach ($this->resolveMatchingQueues($exchange, $routingKey) as $targetQueue) {
            $this->enqueueInQueue($targetQueue, $routingKey, $message);
        }
    }

    public function get(string $queue, bool $autoAck = false): ?AmqpMessage
    {
        $this->assertQueueDeclared($queue);
        $this->expireAffectingQueue($queue);

        $entry = array_shift($this->queues[$queue]['messages']);
        if ($entry === null) {
            return null;
        }

        if ($autoAck) {
            return $entry['message'];
        }

        $deliveryTag = (string) (++$this->deliveryTagSequence);
        $this->unacked[$deliveryTag] = [
            'queue' => $queue,
            'message' => $entry['message'],
            'expiresAtMs' => $entry['expiresAtMs'],
        ];

        return $entry['message']->withDeliveryTag($deliveryTag);
    }

    public function ack(string $deliveryTag): void
    {
        if (!isset($this->unacked[$deliveryTag])) {
            throw new AmqpException("Unknown delivery tag '{$deliveryTag}'.");
        }

        unset($this->unacked[$deliveryTag]);
    }

    public function nack(string $deliveryTag, bool $requeue = false): void
    {
        $entry = $this->unacked[$deliveryTag] ?? null;
        if ($entry === null) {
            throw new AmqpException("Unknown delivery tag '{$deliveryTag}'.");
        }

        unset($this->unacked[$deliveryTag]);

        if ($requeue) {
            array_unshift($this->queues[$entry['queue']]['messages'], [
                'message' => $entry['message'],
                'expiresAtMs' => $entry['expiresAtMs'],
            ]);

            return;
        }

        $this->deadLetter($entry['queue'], $entry['message']);
    }

    public function purge(string $queue): int
    {
        $this->assertQueueDeclared($queue);
        $this->expireAffectingQueue($queue);

        $count = count($this->queues[$queue]['messages']);
        $this->queues[$queue]['messages'] = [];

        return $count;
    }

    public function messageCount(string $queue): int
    {
        $this->assertQueueDeclared($queue);
        $this->expireAffectingQueue($queue);

        return count($this->queues[$queue]['messages']);
    }

    /**
     * @return list<AmqpMessage>
     */
    public function peek(string $queue, int $limit = 10): array
    {
        $this->assertQueueDeclared($queue);
        if ($limit <= 0) {
            return [];
        }

        $this->expireAffectingQueue($queue);

        return array_map(
            static fn (array $entry): AmqpMessage => $entry['message'],
            array_slice($this->queues[$queue]['messages'], 0, $limit),
        );
    }

    /**
     * Processa mensagens expiradas por TTL (em toda a topologia ou em uma fila específica).
     */
    public function expireMessages(?string $onlyQueue = null): int
    {
        $nowMs = $this->clock->now() * 1000;

        if ($onlyQueue !== null) {
            return $this->expireQueueMessages($onlyQueue, $nowMs);
        }

        $totalExpired = 0;
        for ($pass = 0; $pass < 16; $pass++) {
            $expiredInPass = 0;
            foreach (array_keys($this->queues) as $queueName) {
                $expiredInPass += $this->expireQueueMessages($queueName, $nowMs);
            }
            $totalExpired += $expiredInPass;
            if ($expiredInPass === 0) {
                break;
            }
        }

        return $totalExpired;
    }

    public function hasExchange(string $name): bool
    {
        return isset($this->exchanges[$name]);
    }

    public function hasQueue(string $name): bool
    {
        return isset($this->queues[$name]);
    }

    /**
     * @return array<string, mixed>
     */
    public function getQueueArguments(string $name): array
    {
        $this->assertQueueDeclared($name);

        return $this->queues[$name]['arguments'];
    }

    /**
     * @return array<string, list<string>>
     */
    public function getBindings(string $exchange): array
    {
        $result = [];
        foreach ($this->bindings[$exchange] ?? [] as $routingKey => $queues) {
            $result[$routingKey] = array_keys($queues);
        }

        return $result;
    }

    public function unackedCount(): int
    {
        return count($this->unacked);
    }

    private function assertQueueDeclared(string $queue): void
    {
        if (!isset($this->queues[$queue])) {
            throw new AmqpException("Queue '{$queue}' is not declared.");
        }
    }

    private function enqueueInQueue(string $queue, string $routingKey, AmqpMessage $message): void
    {
        $ttlMs = $message->expirationMs;
        $queueTtl = $this->queues[$queue]['arguments']['x-message-ttl'] ?? null;
        if (is_int($queueTtl) && $queueTtl >= 0) {
            $ttlMs = $ttlMs === null ? $queueTtl : min($ttlMs, $queueTtl);
        }

        $expiresAtMs = $ttlMs !== null ? ($this->clock->now() * 1000) + max(0, $ttlMs) : null;
        $storedMessage = new AmqpMessage(
            body: $message->body,
            deliveryTag: '',
            headers: $message->headers,
            expirationMs: $message->expirationMs,
            routingKey: $message->routingKey !== '' ? $message->routingKey : $routingKey,
        );

        $this->queues[$queue]['messages'][] = [
            'message' => $storedMessage,
            'expiresAtMs' => $expiresAtMs,
        ];
    }

    private function expireAffectingQueue(string $targetQueue): void
    {
        $relevant = $this->collectUpstreamQueues($targetQueue);
        $nowMs = $this->clock->now() * 1000;

        for ($pass = 0; $pass < 16; $pass++) {
            $expiredInPass = 0;
            foreach ($relevant as $queueName) {
                $expiredInPass += $this->expireQueueMessages($queueName, $nowMs);
            }
            if ($expiredInPass === 0) {
                break;
            }
        }
    }

    /**
     * @return list<string>
     */
    private function collectUpstreamQueues(string $targetQueue): array
    {
        $visited = [$targetQueue => true];
        $frontier = [$targetQueue];

        while ($frontier !== []) {
            $current = array_shift($frontier);
            foreach ($this->queues as $candidateName => $definition) {
                if (isset($visited[$candidateName])) {
                    continue;
                }
                if ($this->queueDeadLettersInto($definition['arguments'], $current)) {
                    $visited[$candidateName] = true;
                    $frontier[] = $candidateName;
                }
            }
        }

        return array_keys($visited);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    private function queueDeadLettersInto(array $arguments, string $destinationQueue): bool
    {
        $dlx = $arguments['x-dead-letter-exchange'] ?? null;
        if (!is_string($dlx) || $dlx === '' || !isset($this->exchanges[$dlx])) {
            return false;
        }

        $dlRoutingKey = $arguments['x-dead-letter-routing-key'] ?? null;
        if (is_string($dlRoutingKey) && $dlRoutingKey !== '') {
            return in_array($destinationQueue, $this->resolveMatchingQueues($dlx, $dlRoutingKey), true);
        }

        foreach ($this->bindings[$dlx] ?? [] as $queues) {
            if (isset($queues[$destinationQueue])) {
                return true;
            }
        }

        return false;
    }

    private function expireQueueMessages(string $queueName, int $nowMs): int
    {
        if (!isset($this->queues[$queueName])) {
            return 0;
        }

        $remaining = [];
        $expiredEntries = [];
        foreach ($this->queues[$queueName]['messages'] as $entry) {
            if ($entry['expiresAtMs'] !== null && $nowMs >= $entry['expiresAtMs']) {
                $expiredEntries[] = $entry['message'];
            } else {
                $remaining[] = $entry;
            }
        }

        if ($expiredEntries === []) {
            return 0;
        }

        $this->queues[$queueName]['messages'] = $remaining;

        foreach ($expiredEntries as $message) {
            $this->deadLetter($queueName, $message);
        }

        return count($expiredEntries);
    }

    private function deadLetter(string $queueName, AmqpMessage $message): void
    {
        $arguments = $this->queues[$queueName]['arguments'];
        $dlx = $arguments['x-dead-letter-exchange'] ?? null;
        if (!is_string($dlx) || $dlx === '') {
            return;
        }

        $dlRoutingKey = $arguments['x-dead-letter-routing-key'] ?? null;
        $targetRoutingKey = is_string($dlRoutingKey) && $dlRoutingKey !== ''
            ? $dlRoutingKey
            : $message->routingKey;

        $deadLettered = new AmqpMessage(
            body: $message->body,
            deliveryTag: '',
            headers: $message->headers,
            expirationMs: null,
            routingKey: $targetRoutingKey,
        );

        $this->publish($dlx, $targetRoutingKey, $deadLettered);
    }

    /**
     * @return list<string>
     */
    private function resolveMatchingQueues(string $exchange, string $routingKey): array
    {
        $type = $this->exchanges[$exchange]['type'];
        $exchangeBindings = $this->bindings[$exchange] ?? [];
        if ($exchangeBindings === []) {
            return [];
        }

        if ($type === 'direct') {
            return array_keys($exchangeBindings[$routingKey] ?? []);
        }

        $matched = [];
        foreach ($exchangeBindings as $bindingKey => $queues) {
            if ($type === 'fanout' || $type === 'headers' || $this->matchesTopic($bindingKey, $routingKey)) {
                foreach (array_keys($queues) as $queue) {
                    $matched[$queue] = true;
                }
            }
        }

        return array_keys($matched);
    }

    private function matchesTopic(string $pattern, string $routingKey): bool
    {
        if ($pattern === $routingKey || $pattern === '#') {
            return true;
        }

        return $this->matchTopicParts(explode('.', $pattern), 0, explode('.', $routingKey), 0);
    }

    /**
     * @param list<string> $patternParts
     * @param list<string> $keyParts
     */
    private function matchTopicParts(array $patternParts, int $pIndex, array $keyParts, int $kIndex): bool
    {
        $pCount = count($patternParts);
        $kCount = count($keyParts);

        while ($pIndex < $pCount && $kIndex < $kCount) {
            $token = $patternParts[$pIndex];
            if ($token === '#') {
                if ($pIndex === $pCount - 1) {
                    return true;
                }
                for ($next = $kIndex; $next <= $kCount; $next++) {
                    if ($this->matchTopicParts($patternParts, $pIndex + 1, $keyParts, $next)) {
                        return true;
                    }
                }

                return false;
            }

            if ($token !== '*' && $token !== $keyParts[$kIndex]) {
                return false;
            }

            $pIndex++;
            $kIndex++;
        }

        while ($pIndex < $pCount && $patternParts[$pIndex] === '#') {
            $pIndex++;
        }

        return $pIndex === $pCount && $kIndex === $kCount;
    }
}
