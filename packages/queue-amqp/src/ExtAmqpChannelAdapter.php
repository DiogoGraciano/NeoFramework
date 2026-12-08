<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

use Closure;
use Throwable;

/**
 * Adapter dinâmico sobre a extensão nativa `ext-amqp` (`AMQPExchange` e `AMQPQueue`).
 *
 * Verifica `extension_loaded('amqp')` em tempo de execução sem depender
 * estaticamente das classes ou constantes da extensão na análise estática.
 */
final class ExtAmqpChannelAdapter implements AmqpChannelInterface
{
    private readonly ?Closure $exchangeFactory;
    private readonly ?Closure $queueFactory;

    /** @var array<string, object> */
    private array $exchanges = [];

    /** @var array<string, object> */
    private array $queues = [];

    /** @var array<string, object> */
    private array $deliveryQueues = [];

    /**
     * @param (callable(object): object)|null $exchangeFactory
     * @param (callable(object): object)|null $queueFactory
     */
    public function __construct(
        private readonly object $channel,
        private readonly AmqpConfig $config = new AmqpConfig(),
        ?callable $exchangeFactory = null,
        ?callable $queueFactory = null,
    ) {
        $this->exchangeFactory = $exchangeFactory !== null ? Closure::fromCallable($exchangeFactory) : null;
        $this->queueFactory = $queueFactory !== null ? Closure::fromCallable($queueFactory) : null;
    }

    /**
     * @param array<string, mixed> $connectionConfig
     */
    public static function connect(array $connectionConfig = [], AmqpConfig $config = new AmqpConfig()): self
    {
        if (!extension_loaded('amqp') || !class_exists('AMQPConnection') || !class_exists('AMQPChannel')) {
            throw new AmqpException('The ext-amqp PHP extension is required by ExtAmqpChannelAdapter.');
        }

        $connectionClass = 'AMQPConnection';
        $channelClass = 'AMQPChannel';

        try {
            $connection = new $connectionClass($connectionConfig);
            self::invoke($connection, 'connect');

            $channel = new $channelClass($connection);
            self::invoke($channel, 'setPrefetchCount', $config->prefetchCount);

            return new self($channel, $config);
        } catch (AmqpException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AmqpException('Failed to connect via ext-amqp: ' . $e->getMessage(), 0, $e);
        }
    }

    public function declareExchange(string $name, string $type = 'direct', bool $durable = true): void
    {
        $exchange = $this->createExchange();
        self::invoke($exchange, 'setName', $name);
        self::invoke($exchange, 'setType', $type);
        self::invoke($exchange, 'setFlags', $durable ? $this->flag('AMQP_DURABLE', 2) : $this->flag('AMQP_NOPARAM', 0));
        self::invoke($exchange, 'declareExchange');

        $this->exchanges[$name] = $exchange;
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function declareQueue(string $name, bool $durable = true, array $arguments = []): void
    {
        $queue = $this->createQueue();
        self::invoke($queue, 'setName', $name);
        self::invoke($queue, 'setFlags', $durable ? $this->flag('AMQP_DURABLE', 2) : $this->flag('AMQP_NOPARAM', 0));
        if ($arguments !== []) {
            self::invoke($queue, 'setArguments', $arguments);
        }
        self::invoke($queue, 'declareQueue');

        $this->queues[$name] = $queue;
    }

    public function bindQueue(string $queue, string $exchange, string $routingKey): void
    {
        $queueObject = $this->getOrCreateQueue($queue);
        self::invoke($queueObject, 'bind', $exchange, $routingKey);
    }

    public function publish(string $exchange, string $routingKey, AmqpMessage $message): void
    {
        $exchangeObject = $this->getOrCreateExchange($exchange);
        $attributes = [
            'delivery_mode' => $this->config->durable ? 2 : 1,
            'content_type' => 'application/json',
        ];

        if ($message->expirationMs !== null) {
            $attributes['expiration'] = (string) max(0, $message->expirationMs);
        }

        if ($message->headers !== []) {
            $attributes['headers'] = $message->headers;
        }

        self::invoke(
            $exchangeObject,
            'publish',
            $message->body,
            $routingKey,
            $this->flag('AMQP_NOPARAM', 0),
            $attributes,
        );
    }

    public function get(string $queue, bool $autoAck = false): ?AmqpMessage
    {
        $queueObject = $this->getOrCreateQueue($queue);
        $flags = $autoAck ? $this->flag('AMQP_AUTOACK', 128) : $this->flag('AMQP_NOPARAM', 0);

        $envelope = self::invoke($queueObject, 'get', $flags);
        if (!is_object($envelope)) {
            return null;
        }

        $body = (string) self::invoke($envelope, 'getBody');
        $deliveryTag = (string) (self::invoke($envelope, 'getDeliveryTag') ?? '');

        $rawHeaders = method_exists($envelope, 'getHeaders') ? self::invoke($envelope, 'getHeaders') : [];
        $headers = [];
        if (is_array($rawHeaders)) {
            foreach ($rawHeaders as $key => $value) {
                $headers[(string) $key] = $value;
            }
        }

        $rawExpiration = method_exists($envelope, 'getExpiration') ? self::invoke($envelope, 'getExpiration') : null;
        $expirationMs = null;
        if (is_int($rawExpiration)) {
            $expirationMs = $rawExpiration;
        } elseif (is_string($rawExpiration) && $rawExpiration !== '' && is_numeric($rawExpiration)) {
            $expirationMs = (int) $rawExpiration;
        }

        $routingKey = method_exists($envelope, 'getRoutingKey')
            ? (string) (self::invoke($envelope, 'getRoutingKey') ?? '')
            : '';

        if (!$autoAck && $deliveryTag !== '') {
            $this->deliveryQueues[$deliveryTag] = $queueObject;
        }

        return new AmqpMessage(
            body: $body,
            deliveryTag: $deliveryTag,
            headers: $headers,
            expirationMs: $expirationMs,
            routingKey: $routingKey,
        );
    }

    public function ack(string $deliveryTag): void
    {
        $queueObject = $this->deliveryQueues[$deliveryTag] ?? null;
        if ($queueObject === null) {
            throw new AmqpException("Unknown delivery tag '{$deliveryTag}'.");
        }

        unset($this->deliveryQueues[$deliveryTag]);
        $tag = ctype_digit($deliveryTag) ? (int) $deliveryTag : $deliveryTag;
        self::invoke($queueObject, 'ack', $tag);
    }

    public function nack(string $deliveryTag, bool $requeue = false): void
    {
        $queueObject = $this->deliveryQueues[$deliveryTag] ?? null;
        if ($queueObject === null) {
            throw new AmqpException("Unknown delivery tag '{$deliveryTag}'.");
        }

        unset($this->deliveryQueues[$deliveryTag]);
        $tag = ctype_digit($deliveryTag) ? (int) $deliveryTag : $deliveryTag;
        $flags = $requeue ? $this->flag('AMQP_REQUEUE', 16384) : $this->flag('AMQP_NOPARAM', 0);
        self::invoke($queueObject, 'nack', $tag, $flags);
    }

    public function purge(string $queue): int
    {
        $countBefore = $this->messageCount($queue);
        $queueObject = $this->getOrCreateQueue($queue);
        $result = self::invoke($queueObject, 'purge');

        return is_int($result) ? $result : $countBefore;
    }

    public function messageCount(string $queue): int
    {
        $passiveQueue = $this->createQueue();
        self::invoke($passiveQueue, 'setName', $queue);
        self::invoke($passiveQueue, 'setFlags', $this->flag('AMQP_PASSIVE', 4));
        $count = self::invoke($passiveQueue, 'declareQueue');

        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * @return list<AmqpMessage>
     */
    public function peek(string $queue, int $limit = 10): array
    {
        return [];
    }

    private function getOrCreateExchange(string $name): object
    {
        if (isset($this->exchanges[$name])) {
            return $this->exchanges[$name];
        }

        $exchange = $this->createExchange();
        self::invoke($exchange, 'setName', $name);
        $this->exchanges[$name] = $exchange;

        return $exchange;
    }

    private function getOrCreateQueue(string $name): object
    {
        if (isset($this->queues[$name])) {
            return $this->queues[$name];
        }

        $queue = $this->createQueue();
        self::invoke($queue, 'setName', $name);
        $this->queues[$name] = $queue;

        return $queue;
    }

    private function createExchange(): object
    {
        if ($this->exchangeFactory !== null) {
            return ($this->exchangeFactory)($this->channel);
        }

        if (!extension_loaded('amqp') || !class_exists('AMQPExchange')) {
            throw new AmqpException('The ext-amqp PHP extension is required by ExtAmqpChannelAdapter.');
        }

        $exchangeClass = 'AMQPExchange';

        return new $exchangeClass($this->channel);
    }

    private function createQueue(): object
    {
        if ($this->queueFactory !== null) {
            return ($this->queueFactory)($this->channel);
        }

        if (!extension_loaded('amqp') || !class_exists('AMQPQueue')) {
            throw new AmqpException('The ext-amqp PHP extension is required by ExtAmqpChannelAdapter.');
        }

        $queueClass = 'AMQPQueue';

        return new $queueClass($this->channel);
    }

    private function flag(string $constantName, int $fallback): int
    {
        if (defined($constantName)) {
            $value = constant($constantName);
            if (is_int($value)) {
                return $value;
            }
        }

        return $fallback;
    }

    private static function invoke(object $target, string $method, mixed ...$args): mixed
    {
        if (!method_exists($target, $method)) {
            throw new AmqpException(sprintf('Method %s::%s() does not exist.', $target::class, $method));
        }

        $callable = [$target, $method];
        if (!is_callable($callable)) {
            throw new AmqpException(sprintf('Method %s::%s() is not callable.', $target::class, $method));
        }

        try {
            return $callable(...$args);
        } catch (AmqpException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AmqpException(sprintf('ext-amqp call %s::%s() failed: %s', $target::class, $method, $e->getMessage()), 0, $e);
        }
    }
}
