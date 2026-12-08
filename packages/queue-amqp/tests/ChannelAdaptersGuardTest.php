<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp\Tests;

use NeoFramework\QueueAmqp\AmqpConfig;
use NeoFramework\QueueAmqp\AmqpException;
use NeoFramework\QueueAmqp\AmqpMessage;
use NeoFramework\QueueAmqp\ExtAmqpChannelAdapter;
use NeoFramework\QueueAmqp\PhpAmqpLibChannelAdapter;
use PHPUnit\Framework\TestCase;
use stdClass;

final class ChannelAdaptersGuardTest extends TestCase
{
    public function testPhpAmqpLibConnectThrowsWhenSdkIsMissing(): void
    {
        $this->expectException(AmqpException::class);
        $this->expectExceptionMessage('php-amqplib');

        PhpAmqpLibChannelAdapter::connect();
    }

    public function testPhpAmqpLibPublishThrowsWithoutAmqpMessageClassOrFactory(): void
    {
        $adapter = new PhpAmqpLibChannelAdapter(new stdClass());

        $this->expectException(AmqpException::class);
        $this->expectExceptionMessage('php-amqplib');

        $adapter->publish('neo.jobs', 'default', new AmqpMessage('{"ok":true}'));
    }

    public function testPhpAmqpLibMissingChannelMethodThrowsAmqpException(): void
    {
        $adapter = new PhpAmqpLibChannelAdapter(new stdClass());

        $this->expectException(AmqpException::class);
        $this->expectExceptionMessage('does not exist');

        $adapter->declareExchange('neo.jobs');
    }

    public function testPhpAmqpLibDynamicDelegationAgainstStubChannel(): void
    {
        $stubChannel = new class () {
            /** @var list<array<int, mixed>> */
            public array $calls = [];
            public ?object $nextMessage = null;

            public function exchange_declare(
                string $exchange,
                string $type,
                bool $passive,
                bool $durable,
                bool $autoDelete,
                bool $internal,
                bool $nowait,
                array $arguments,
            ): void {
                $this->calls[] = ['exchange_declare', $exchange, $type, $durable];
            }

            public function queue_declare(
                string $queue,
                bool $passive,
                bool $durable = false,
                bool $exclusive = false,
                bool $autoDelete = false,
                bool $nowait = false,
                mixed $arguments = [],
            ): array {
                $this->calls[] = ['queue_declare', $queue, $passive, $durable, $arguments];

                return [$queue, 4, 1];
            }

            public function queue_bind(string $queue, string $exchange, string $routingKey): void
            {
                $this->calls[] = ['queue_bind', $queue, $exchange, $routingKey];
            }

            public function basic_publish(object $msg, string $exchange, string $routingKey): void
            {
                $this->calls[] = ['basic_publish', $msg, $exchange, $routingKey];
            }

            public function basic_get(string $queue, bool $noAck): ?object
            {
                $this->calls[] = ['basic_get', $queue, $noAck];

                return $this->nextMessage;
            }

            public function basic_ack(int|string $deliveryTag, bool $multiple): void
            {
                $this->calls[] = ['basic_ack', $deliveryTag, $multiple];
            }

            public function basic_nack(int|string $deliveryTag, bool $multiple, bool $requeue): void
            {
                $this->calls[] = ['basic_nack', $deliveryTag, $multiple, $requeue];
            }

            public function queue_purge(string $queue): int
            {
                $this->calls[] = ['queue_purge', $queue];

                return 3;
            }
        };

        $adapter = new PhpAmqpLibChannelAdapter(
            channel: $stubChannel,
            config: new AmqpConfig(durable: true),
            messageFactory: static fn (string $body, array $properties): object => (object) [
                'body' => $body,
                'properties' => $properties,
            ],
        );

        $adapter->declareExchange('neo.jobs', 'direct', true);
        $adapter->declareQueue('emails', true, ['x-dead-letter-exchange' => 'neo.jobs.dlx']);
        $adapter->bindQueue('emails', 'neo.jobs', 'emails');
        $adapter->publish('neo.jobs', 'emails', new AmqpMessage(
            body: '{"id":"1"}',
            headers: ['x-job-id' => '1'],
            expirationMs: 2500,
            routingKey: 'emails',
        ));

        self::assertNull($adapter->get('emails'));

        $stubChannel->nextMessage = new class () {
            public function getBody(): string
            {
                return '{"id":"1"}';
            }

            public function getDeliveryTag(): int
            {
                return 7;
            }

            public function getRoutingKey(): string
            {
                return 'emails';
            }

            public function get_properties(): array
            {
                return [
                    'expiration' => '2500',
                    'application_headers' => new class () {
                        public function getNativeData(): array
                        {
                            return ['x-job-id' => '1'];
                        }
                    },
                ];
            }
        };

        $received = $adapter->get('emails');
        self::assertNotNull($received);
        self::assertSame('{"id":"1"}', $received->body);
        self::assertSame('7', $received->deliveryTag);
        self::assertSame('emails', $received->routingKey);
        self::assertSame(2500, $received->expirationMs);
        self::assertSame(['x-job-id' => '1'], $received->headers);

        $adapter->ack('7');
        $adapter->nack('8', true);
        self::assertSame(3, $adapter->purge('emails'));
        self::assertSame(4, $adapter->messageCount('emails'));
        self::assertSame([], $adapter->peek('emails'));

        self::assertSame(['exchange_declare', 'neo.jobs', 'direct', true], $stubChannel->calls[0]);
        self::assertSame(['queue_bind', 'emails', 'neo.jobs', 'emails'], $stubChannel->calls[2]);
        self::assertSame('basic_publish', $stubChannel->calls[3][0]);
        self::assertSame('2500', $stubChannel->calls[3][1]->properties['expiration']);
        self::assertSame(['basic_ack', 7, false], $stubChannel->calls[6]);
        self::assertSame(['basic_nack', 8, false, true], $stubChannel->calls[7]);
    }

    public function testExtAmqpConnectThrowsWhenExtensionIsMissing(): void
    {
        $this->expectException(AmqpException::class);
        $this->expectExceptionMessage('ext-amqp');

        ExtAmqpChannelAdapter::connect();
    }

    public function testExtAmqpDeclareExchangeThrowsWithoutExtensionOrFactory(): void
    {
        $adapter = new ExtAmqpChannelAdapter(new stdClass());

        $this->expectException(AmqpException::class);
        $this->expectExceptionMessage('ext-amqp');

        $adapter->declareExchange('neo.jobs');
    }

    public function testExtAmqpAckRejectsUnknownDeliveryTag(): void
    {
        $adapter = new ExtAmqpChannelAdapter(new stdClass());

        $this->expectException(AmqpException::class);
        $this->expectExceptionMessage('Unknown delivery tag');

        $adapter->ack('999');
    }

    public function testExtAmqpDynamicDelegationAgainstStubs(): void
    {
        $exchangeStub = new class () {
            /** @var list<array<int, mixed>> */
            public array $calls = [];
            public string $name = '';
            public string $type = '';
            public int $flags = 0;

            public function setName(string $name): void
            {
                $this->name = $name;
            }

            public function setType(string $type): void
            {
                $this->type = $type;
            }

            public function setFlags(int $flags): void
            {
                $this->flags = $flags;
            }

            public function declareExchange(): bool
            {
                $this->calls[] = ['declareExchange', $this->name, $this->type, $this->flags];

                return true;
            }

            public function publish(string $body, string $routingKey, int $flags, array $attributes): bool
            {
                $this->calls[] = ['publish', $body, $routingKey, $flags, $attributes];

                return true;
            }
        };

        $createdQueues = [];
        $queueFactory = static function () use (&$createdQueues): object {
            $queue = new class () {
                /** @var list<array<int, mixed>> */
                public array $calls = [];
                public string $name = '';
                public int $flags = 0;
                public ?object $nextEnvelope = null;

                public function setName(string $name): void
                {
                    $this->name = $name;
                }

                public function setFlags(int $flags): void
                {
                    $this->flags = $flags;
                }

                public function setArguments(array $arguments): void
                {
                    $this->calls[] = ['setArguments', $arguments];
                }

                public function declareQueue(): int
                {
                    $this->calls[] = ['declareQueue', $this->name, $this->flags];

                    return 5;
                }

                public function bind(string $exchange, string $routingKey): bool
                {
                    $this->calls[] = ['bind', $exchange, $routingKey];

                    return true;
                }

                public function get(int $flags): object|false
                {
                    $this->calls[] = ['get', $flags];

                    return $this->nextEnvelope ?? false;
                }

                public function ack(int|string $deliveryTag): bool
                {
                    $this->calls[] = ['ack', $deliveryTag];

                    return true;
                }

                public function nack(int|string $deliveryTag, int $flags): bool
                {
                    $this->calls[] = ['nack', $deliveryTag, $flags];

                    return true;
                }

                public function purge(): bool
                {
                    $this->calls[] = ['purge'];

                    return true;
                }
            };
            $createdQueues[] = $queue;

            return $queue;
        };

        $adapter = new ExtAmqpChannelAdapter(
            channel: new stdClass(),
            config: new AmqpConfig(durable: true),
            exchangeFactory: static fn (): object => $exchangeStub,
            queueFactory: $queueFactory,
        );

        $adapter->declareExchange('neo.jobs', 'direct', true);
        $adapter->declareQueue('emails', true, ['x-dead-letter-exchange' => 'neo.jobs.dlx']);
        $adapter->bindQueue('emails', 'neo.jobs', 'emails');
        $adapter->publish('neo.jobs', 'emails', new AmqpMessage(
            body: '{"job":"welcome"}',
            headers: ['x-attempt' => 1],
            expirationMs: 5000,
        ));

        self::assertNull($adapter->get('emails'));

        $primaryQueueStub = $createdQueues[0];
        $primaryQueueStub->nextEnvelope = new class () {
            public function getBody(): string
            {
                return '{"job":"welcome"}';
            }

            public function getDeliveryTag(): int
            {
                return 12;
            }

            public function getHeaders(): array
            {
                return ['x-attempt' => 1];
            }

            public function getExpiration(): string
            {
                return '5000';
            }

            public function getRoutingKey(): string
            {
                return 'emails';
            }
        };

        $message = $adapter->get('emails');
        self::assertNotNull($message);
        self::assertSame('12', $message->deliveryTag);
        self::assertSame(['x-attempt' => 1], $message->headers);
        self::assertSame(5000, $message->expirationMs);
        self::assertSame('emails', $message->routingKey);

        $adapter->ack('12');

        $primaryQueueStub->nextEnvelope = new class () {
            public function getBody(): string
            {
                return '{"job":"retry"}';
            }

            public function getDeliveryTag(): int
            {
                return 13;
            }
        };
        $second = $adapter->get('emails');
        self::assertNotNull($second);
        $adapter->nack('13', true);

        self::assertSame(5, $adapter->messageCount('emails'));
        self::assertSame(5, $adapter->purge('emails'));
        self::assertSame([], $adapter->peek('emails'));

        self::assertSame(['declareExchange', 'neo.jobs', 'direct', 2], $exchangeStub->calls[0]);
        self::assertSame('publish', $exchangeStub->calls[1][0]);
        self::assertSame('5000', $exchangeStub->calls[1][4]['expiration']);
        self::assertContains(['ack', 12], $primaryQueueStub->calls);
        self::assertContains(['nack', 13, 16384], $primaryQueueStub->calls);
        self::assertContains(['purge'], $primaryQueueStub->calls);
        self::assertSame(2, $primaryQueueStub->flags);
    }
}
