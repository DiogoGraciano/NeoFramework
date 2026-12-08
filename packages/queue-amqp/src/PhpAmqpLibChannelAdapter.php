<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

use Closure;
use Throwable;

/**
 * Adapter dinâmico sobre `PhpAmqpLib\Channel\AMQPChannel`.
 *
 * Não referencia classes de `php-amqplib` estaticamente para permitir que o
 * pacote seja analisado pelo PHPStan e carregado mesmo sem a biblioteca instalada.
 */
final class PhpAmqpLibChannelAdapter implements AmqpChannelInterface
{
    private const string CONNECTION_CLASS = 'PhpAmqpLib\\Connection\\AMQPStreamConnection';
    private const string MESSAGE_CLASS = 'PhpAmqpLib\\Message\\AMQPMessage';
    private const string TABLE_CLASS = 'PhpAmqpLib\\Wire\\AMQPTable';

    private readonly ?Closure $messageFactory;

    /**
     * @param (callable(string, array<string, mixed>): object)|null $messageFactory
     */
    public function __construct(
        private readonly object $channel,
        private readonly AmqpConfig $config = new AmqpConfig(),
        ?callable $messageFactory = null,
    ) {
        $this->messageFactory = $messageFactory !== null ? Closure::fromCallable($messageFactory) : null;
    }

    public static function connect(
        string $host = '127.0.0.1',
        int $port = 5672,
        string $user = 'guest',
        string $password = 'guest',
        string $vhost = '/',
        AmqpConfig $config = new AmqpConfig(),
    ): self {
        if (!class_exists(self::CONNECTION_CLASS) || !class_exists(self::MESSAGE_CLASS)) {
            throw new AmqpException('The php-amqplib/php-amqplib package is required by PhpAmqpLibChannelAdapter.');
        }

        $connectionClass = self::CONNECTION_CLASS;

        try {
            $connection = new $connectionClass($host, $port, $user, $password, $vhost);
            $channel = self::invoke($connection, 'channel');
            if (!is_object($channel)) {
                throw new AmqpException('PhpAmqpLib connection::channel() did not return an object.');
            }
            if (method_exists($channel, 'basic_qos')) {
                self::invoke($channel, 'basic_qos', null, $config->prefetchCount, null);
            }

            return new self($channel, $config);
        } catch (AmqpException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new AmqpException('Failed to connect via php-amqplib: ' . $e->getMessage(), 0, $e);
        }
    }

    public function declareExchange(string $name, string $type = 'direct', bool $durable = true): void
    {
        self::invoke($this->channel, 'exchange_declare', $name, $type, false, $durable, false, false, false, []);
    }

    /**
     * @param array<string, mixed> $arguments
     */
    public function declareQueue(string $name, bool $durable = true, array $arguments = []): void
    {
        $tableClass = self::TABLE_CLASS;
        $wireArguments = $arguments !== [] && class_exists($tableClass)
            ? new $tableClass($arguments)
            : $arguments;

        self::invoke($this->channel, 'queue_declare', $name, false, $durable, false, false, false, $wireArguments);
    }

    public function bindQueue(string $queue, string $exchange, string $routingKey): void
    {
        self::invoke($this->channel, 'queue_bind', $queue, $exchange, $routingKey);
    }

    public function publish(string $exchange, string $routingKey, AmqpMessage $message): void
    {
        $properties = [
            'delivery_mode' => $this->config->durable ? 2 : 1,
            'content_type' => 'application/json',
        ];

        if ($message->expirationMs !== null) {
            $properties['expiration'] = (string) max(0, $message->expirationMs);
        }

        if ($message->headers !== []) {
            $tableClass = self::TABLE_CLASS;
            $properties['application_headers'] = class_exists($tableClass)
                ? new $tableClass($message->headers)
                : $message->headers;
        }

        $amqpMessage = $this->createRawMessage($message->body, $properties);
        self::invoke($this->channel, 'basic_publish', $amqpMessage, $exchange, $routingKey);
    }

    public function get(string $queue, bool $autoAck = false): ?AmqpMessage
    {
        $raw = self::invoke($this->channel, 'basic_get', $queue, $autoAck);
        if (!is_object($raw)) {
            return null;
        }

        $body = method_exists($raw, 'getBody')
            ? (string) self::invoke($raw, 'getBody')
            : (property_exists($raw, 'body') ? (string) $raw->body : '');

        $deliveryTag = method_exists($raw, 'getDeliveryTag')
            ? (string) (self::invoke($raw, 'getDeliveryTag') ?? '')
            : '';

        $routingKey = method_exists($raw, 'getRoutingKey')
            ? (string) (self::invoke($raw, 'getRoutingKey') ?? '')
            : '';

        $properties = method_exists($raw, 'get_properties')
            ? self::invoke($raw, 'get_properties')
            : [];
        $properties = is_array($properties) ? $properties : [];

        $headers = $this->extractHeaders($properties);
        $expirationMs = $this->extractExpiration($properties);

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
        $tag = ctype_digit($deliveryTag) ? (int) $deliveryTag : $deliveryTag;
        self::invoke($this->channel, 'basic_ack', $tag, false);
    }

    public function nack(string $deliveryTag, bool $requeue = false): void
    {
        $tag = ctype_digit($deliveryTag) ? (int) $deliveryTag : $deliveryTag;
        self::invoke($this->channel, 'basic_nack', $tag, false, $requeue);
    }

    public function purge(string $queue): int
    {
        $result = self::invoke($this->channel, 'queue_purge', $queue);

        return is_int($result) ? $result : 0;
    }

    public function messageCount(string $queue): int
    {
        $result = self::invoke($this->channel, 'queue_declare', $queue, true);
        if (is_array($result) && isset($result[1]) && is_numeric($result[1])) {
            return (int) $result[1];
        }

        return 0;
    }

    /**
     * @return list<AmqpMessage>
     */
    public function peek(string $queue, int $limit = 10): array
    {
        return [];
    }

    /**
     * @param array<string, mixed> $properties
     */
    private function createRawMessage(string $body, array $properties): object
    {
        if ($this->messageFactory !== null) {
            return ($this->messageFactory)($body, $properties);
        }

        if (!class_exists(self::MESSAGE_CLASS)) {
            throw new AmqpException('The php-amqplib/php-amqplib package is required by PhpAmqpLibChannelAdapter.');
        }

        $messageClass = self::MESSAGE_CLASS;

        return new $messageClass($body, $properties);
    }

    /**
     * @param array<mixed, mixed> $properties
     * @return array<string, mixed>
     */
    private function extractHeaders(array $properties): array
    {
        $rawHeaders = $properties['application_headers'] ?? null;
        if (is_object($rawHeaders) && method_exists($rawHeaders, 'getNativeData')) {
            $native = self::invoke($rawHeaders, 'getNativeData');

            return is_array($native) ? $this->normalizeHeaderKeys($native) : [];
        }

        return is_array($rawHeaders) ? $this->normalizeHeaderKeys($rawHeaders) : [];
    }

    /**
     * @param array<mixed, mixed> $headers
     * @return array<string, mixed>
     */
    private function normalizeHeaderKeys(array $headers): array
    {
        $normalized = [];
        foreach ($headers as $key => $value) {
            $normalized[(string) $key] = $value;
        }

        return $normalized;
    }

    /**
     * @param array<mixed, mixed> $properties
     */
    private function extractExpiration(array $properties): ?int
    {
        $raw = $properties['expiration'] ?? null;
        if (is_int($raw)) {
            return $raw;
        }
        if (is_string($raw) && $raw !== '' && is_numeric($raw)) {
            return (int) $raw;
        }

        return null;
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
            throw new AmqpException(sprintf('PhpAmqpLib call %s::%s() failed: %s', $target::class, $method, $e->getMessage()), 0, $e);
        }
    }
}
