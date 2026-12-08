<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Tests;

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use NeoFramework\Broadcast\Adapters\SwooleWebSocketAdapter;
use NeoFramework\Broadcast\Adapters\WorkermanWebSocketAdapter;
use NeoFramework\Broadcast\BroadcastException;
use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\Channel;
use NeoFramework\Broadcast\ChannelType;
use NeoFramework\Broadcast\MercureBroadcaster;
use NeoFramework\Broadcast\NullBroadcaster;
use NeoFramework\Broadcast\RedisSseBroadcaster;
use NeoFramework\Broadcast\Testing\FakeBroadcaster;
use NeoFramework\Broadcast\Transports\InMemoryPubSubTransport;
use NeoFramework\Broadcast\Transports\PhpRedisPubSubTransport;
use NeoFramework\Broadcast\WebSocketBroadcaster;
use NeoFramework\Core\Auth\JwtService;
use NeoFramework\Core\Testing\FakeClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use Redis as PhpRedis;
use RuntimeException;

final class BroadcastersTest extends TestCase
{
    private const JWT_SECRET = '0123456789abcdef0123456789abcdef';

    #[DataProvider('channelProvider')]
    public function testChannelParsesTypeAndPrefixes(
        string $rawName,
        ChannelType $expectedType,
        string $expectedBaseName,
        bool $isPublic,
        bool $isPrivate,
        bool $isPresence,
    ): void {
        $channel = Channel::parse($rawName);

        self::assertSame($rawName, $channel->name);
        self::assertSame($expectedType, $channel->type);
        self::assertSame($expectedBaseName, $channel->baseName());
        self::assertSame($isPublic, $channel->isPublic());
        self::assertSame($isPrivate, $channel->isPrivate());
        self::assertSame($isPresence, $channel->isPresence());
    }

    /**
     * @return iterable<string, array{0:string,1:ChannelType,2:string,3:bool,4:bool,5:bool}>
     */
    public static function channelProvider(): iterable
    {
        yield 'public' => ['announcements', ChannelType::Public, 'announcements', true, false, false];
        yield 'public dotted' => ['orders.42', ChannelType::Public, 'orders.42', true, false, false];
        yield 'private' => ['private-orders.42', ChannelType::Private, 'orders.42', false, true, false];
        yield 'presence' => ['presence-chat.lobby', ChannelType::Presence, 'chat.lobby', false, false, true];
    }

    #[DataProvider('invalidChannelNamesProvider')]
    public function testChannelRejectsInvalidNames(string $name): void
    {
        $this->expectException(InvalidArgumentException::class);

        Channel::parse($name);
    }

    /**
     * @return iterable<string, array{0:string}>
     */
    public static function invalidChannelNamesProvider(): iterable
    {
        yield 'empty' => [''];
        yield 'whitespace' => ['   '];
        yield 'newline' => ["orders.1\norders.2"];
        yield 'empty private suffix' => ['private-'];
        yield 'empty presence suffix' => ['presence-'];
    }

    public function testBroadcastMessageSerializesPayloadAndEnvelope(): void
    {
        $message = new BroadcastMessage(
            channel: 'private-orders.42',
            event: 'order.paid',
            data: ['orderId' => 42, 'url' => 'https://example.com/ok', 'label' => 'Pago'],
            id: 'evt-42',
        );

        self::assertTrue($message->isPrivate());
        self::assertSame('{"orderId":42,"url":"https://example.com/ok","label":"Pago"}', $message->toJsonPayload());
        self::assertSame(
            '{"channel":"private-orders.42","event":"order.paid","data":{"orderId":42,"url":"https://example.com/ok","label":"Pago"},"id":"evt-42"}',
            $message->toJsonEnvelope(),
        );

        $empty = new BroadcastMessage('news', 'ping');
        self::assertFalse($empty->isPrivate());
        self::assertSame('{}', $empty->toJsonPayload());
        self::assertSame('{"channel":"news","event":"ping","data":{}}', $empty->toJsonEnvelope());
    }

    public function testMercureBroadcasterRequiresAtLeast32ByteJwtSecret(): void
    {
        $this->expectException(InvalidArgumentException::class);

        new MercureBroadcaster('https://hub.example.com/.well-known/mercure', 'short-secret');
    }

    public function testMercureBroadcasterPublishesFormUrlEncodedAndGeneratesJwtTokens(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $jwt = new JwtService(self::JWT_SECRET, clock: $clock);

        $capturedRequest = null;
        $httpClient = new class ($capturedRequest) implements ClientInterface {
            public function __construct(private ?RequestInterface &$capturedRequest)
            {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->capturedRequest = $request;

                return new Response(200, [], 'urn:uuid:evt-42');
            }
        };

        $broadcaster = new MercureBroadcaster(
            hubUrl: 'https://mercure.example.com/.well-known/mercure',
            publisherJwt: $jwt,
            httpClient: $httpClient,
        );

        $broadcaster->publish(new BroadcastMessage(
            channel: 'private-orders.42',
            event: 'order.paid',
            data: ['orderId' => 42, 'status' => 'paid'],
            id: 'evt-42',
            private: true,
        ));

        self::assertInstanceOf(RequestInterface::class, $capturedRequest);
        self::assertSame('POST', $capturedRequest->getMethod());
        self::assertSame('https://mercure.example.com/.well-known/mercure', (string) $capturedRequest->getUri());
        self::assertSame('application/x-www-form-urlencoded', $capturedRequest->getHeaderLine('Content-Type'));

        $authHeader = $capturedRequest->getHeaderLine('Authorization');
        self::assertStringStartsWith('Bearer ', $authHeader);

        $publisherToken = $jwt->decode(substr($authHeader, 7));
        self::assertSame(['publish' => ['private-orders.42']], $publisherToken->claim('mercure'));

        $form = [];
        parse_str((string) $capturedRequest->getBody(), $form);
        self::assertSame([
            'topic' => 'private-orders.42',
            'data' => '{"orderId":42,"status":"paid"}',
            'type' => 'order.paid',
            'id' => 'evt-42',
            'private' => 'on',
        ], $form);

        $subscriberJwt = $broadcaster->subscriberToken(['private-orders.42', 'announcements'], ttlSeconds: 1800, subject: 'user-7');
        $decodedSub = $jwt->decode($subscriberJwt);
        self::assertSame('user-7', $decodedSub->subject());
        self::assertSame(['subscribe' => ['private-orders.42', 'announcements']], $decodedSub->claim('mercure'));
        self::assertSame(1_700_001_800, $decodedSub->expiresAt()?->getTimestamp());
    }

    public function testMercureBroadcasterThrowsOnHttpFailureOrTransportError(): void
    {
        $failingClient = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                return new Response(403, [], 'Forbidden');
            }
        };

        $broadcaster = new MercureBroadcaster('https://mercure.example.com/.well-known/mercure', self::JWT_SECRET, httpClient: $failingClient);

        try {
            $broadcaster->publish(new BroadcastMessage('orders.1', 'created', ['id' => 1]));
            self::fail('Expected BroadcastException on 403 Mercure response.');
        } catch (BroadcastException $e) {
            self::assertStringContainsString('HTTP 403', $e->getMessage());
        }

        $throwingClient = new class implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ('Connection refused') extends RuntimeException implements ClientExceptionInterface {
                };
            }
        };

        $broadcaster2 = new MercureBroadcaster('https://mercure.example.com/.well-known/mercure', self::JWT_SECRET, httpClient: $throwingClient);
        $this->expectException(BroadcastException::class);
        $broadcaster2->publish(new BroadcastMessage('orders.1', 'created', ['id' => 1]));
    }

    public function testRedisSseBroadcasterStreamsServerSentEventsDeterministically(): void
    {
        $transport = new InMemoryPubSubTransport();
        $broadcaster = new RedisSseBroadcaster($transport);

        $broadcaster->publish(new BroadcastMessage(
            channel: 'orders.42',
            event: 'order.paid',
            data: ['amount' => 1990],
            id: 'evt-1',
        ));
        $broadcaster->publish(new BroadcastMessage(
            channel: 'other.99',
            event: 'ignored',
            data: ['skip' => true],
        ));
        $broadcaster->publish(new BroadcastMessage(
            channel: 'orders.42',
            event: 'order.shipped',
            data: ['carrier' => 'Correios'],
            id: 'evt-2',
        ));

        $response = $broadcaster->streamResponse(['orders.42'], retryMs: 3000);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('text/event-stream', $response->getHeaderLine('Content-Type'));
        self::assertSame('no', $response->getHeaderLine('X-Accel-Buffering'));
        self::assertSame('no-store, no-cache', $response->getHeaderLine('Cache-Control'));
        self::assertSame('keep-alive', $response->getHeaderLine('Connection'));

        $wire = (string) $response->getBody();
        $expected = "id: evt-1\nevent: order.paid\nretry: 3000\ndata: {\"amount\":1990}\n\n"
            . "id: evt-2\nevent: order.shipped\nretry: 3000\ndata: {\"carrier\":\"Correios\"}\n\n";

        self::assertSame($expected, $wire);
        self::assertSame(1, $transport->pendingCount('other.99'));
        self::assertSame(0, $transport->pendingCount('orders.42'));
    }

    public function testRedisSseBroadcasterSupportsUntilStopCondition(): void
    {
        $transport = new InMemoryPubSubTransport();
        $broadcaster = new RedisSseBroadcaster($transport, pollLimit: 1);

        $broadcaster->publish(new BroadcastMessage('chat.1', 'msg', ['n' => 1], id: '1'));
        $broadcaster->publish(new BroadcastMessage('chat.1', 'msg', ['n' => 2], id: '2'));

        $response = $broadcaster->streamResponse(
            channels: ['chat.1'],
            retryMs: null,
            until: static fn (int $emitted): bool => $emitted >= 1,
        );

        self::assertSame("id: 1\nevent: msg\ndata: {\"n\":1}\n\n", (string) $response->getBody());
        self::assertSame(1, $transport->pendingCount('chat.1'));

        $emptyTransport = new InMemoryPubSubTransport();
        $emptyBroadcaster = new RedisSseBroadcaster($emptyTransport);
        $seenPolls = 0;
        $emptyResponse = $emptyBroadcaster->streamResponse(
            channels: ['chat.1'],
            until: static function (int $emitted, int $polls) use (&$seenPolls): bool {
                $seenPolls = $polls;

                return $polls >= 2;
            },
        );

        self::assertSame('', (string) $emptyResponse->getBody());
        self::assertSame(2, $seenPolls);
    }

    public function testPhpRedisPubSubTransportPublishesAndPollsViaRedisStub(): void
    {
        $redisStub = new class extends PhpRedis {
            /** @var list<array{channel:string,payload:string}> */
            public array $published = [];
            /** @var array<int, mixed> */
            public array $options = [];

            public function __construct()
            {
            }

            public function publish(string $channel, string $message): int
            {
                $this->published[] = ['channel' => $channel, 'payload' => $message];

                return 1;
            }

            public function subscribe(array $channels, callable $cb): bool
            {
                foreach ($this->published as $item) {
                    if (in_array($item['channel'], $channels, true)) {
                        $cb($this, $item['channel'], $item['payload']);
                    }
                }

                return true;
            }

            public function unsubscribe(array $channels): bool
            {
                return true;
            }

            public function getOption(int $option): mixed
            {
                return $this->options[$option] ?? 0;
            }

            public function setOption(int $option, mixed $value): bool
            {
                $this->options[$option] = $value;

                return true;
            }

            public function getLastError(): ?string
            {
                return null;
            }
        };

        $transport = new PhpRedisPubSubTransport($redisStub, prefix: 'app:');
        $transport->publish('orders.1', '{"ok":true}');

        self::assertSame([['channel' => 'app:orders.1', 'payload' => '{"ok":true}']], $redisStub->published);

        $polled = $transport->poll(['orders.1'], limit: 10);
        self::assertSame([['channel' => 'orders.1', 'payload' => '{"ok":true}']], $polled);

        $received = [];
        $transport->subscribe(['orders.1'], static function (string $channel, string $payload) use (&$received): bool {
            $received[] = [$channel, $payload];

            return false;
        });
        self::assertSame([['orders.1', '{"ok":true}']], $received);
    }

    public function testWebSocketBroadcasterWithSwooleDynamicStubAdapter(): void
    {
        $swooleServer = new class {
            /** @var array<int, bool> */
            public array $established = [1 => true, 2 => true, 3 => false];
            /** @var list<array{fd:int,payload:string}> */
            public array $pushed = [];
            /** @var list<int> */
            public array $disconnected = [];

            public function isEstablished(int $fd): bool
            {
                return $this->established[$fd] ?? false;
            }

            public function push(int $fd, string $data): bool
            {
                $this->pushed[] = ['fd' => $fd, 'payload' => $data];

                return true;
            }

            public function disconnect(int $fd): bool
            {
                $this->disconnected[] = $fd;
                $this->established[$fd] = false;

                return true;
            }
        };

        $broadcaster = new WebSocketBroadcaster(new SwooleWebSocketAdapter($swooleServer));
        $broadcaster->subscribe(1, 'chat.lobby');
        $broadcaster->subscribe(2, 'chat.lobby');
        $broadcaster->subscribe(3, 'chat.lobby');
        $broadcaster->subscribe(2, 'alerts');

        self::assertSame([1, 2, 3], $broadcaster->subscribers('chat.lobby'));
        self::assertSame(['chat.lobby', 'alerts'], $broadcaster->channelsFor(2));

        $broadcaster->publish(new BroadcastMessage('chat.lobby', 'message.sent', ['body' => 'Oi']));

        self::assertCount(2, $swooleServer->pushed);
        self::assertSame(1, $swooleServer->pushed[0]['fd']);
        self::assertSame(2, $swooleServer->pushed[1]['fd']);
        self::assertSame(
            '{"channel":"chat.lobby","event":"message.sent","data":{"body":"Oi"}}',
            $swooleServer->pushed[0]['payload'],
        );
        // Conexão 3 (não estabelecida) foi removida automaticamente no publish.
        self::assertSame([1, 2], $broadcaster->subscribers('chat.lobby'));

        $broadcaster->unsubscribe(1, 'chat.lobby');
        self::assertSame([2], $broadcaster->subscribers('chat.lobby'));

        $broadcaster->disconnect(2, close: true);
        self::assertSame([], $broadcaster->subscribers('chat.lobby'));
        self::assertSame([], $broadcaster->subscribers('alerts'));
        self::assertSame([2], $swooleServer->disconnected);
    }

    public function testWebSocketBroadcasterWithWorkermanDynamicStubAdapter(): void
    {
        $conn1 = new class {
            public int $id = 101;
            /** @var list<string> */
            public array $sent = [];
            public bool $closed = false;

            public function send(string $payload): bool
            {
                $this->sent[] = $payload;

                return true;
            }

            public function close(): void
            {
                $this->closed = true;
            }
        };

        $conn2 = new class {
            public int $id = 102;
            /** @var list<string> */
            public array $sent = [];

            public function send(string $payload): bool
            {
                $this->sent[] = $payload;

                return true;
            }
        };

        $worker = (object) ['connections' => [102 => $conn2]];
        $adapter = new WorkermanWebSocketAdapter($worker);
        $id1 = $adapter->registerConnection($conn1);

        $broadcaster = new WebSocketBroadcaster($adapter);
        $broadcaster->subscribe($id1, 'orders.42');
        $broadcaster->subscribe(102, 'orders.42');

        $broadcaster->publish(new BroadcastMessage('orders.42', 'order.updated', ['status' => 'shipped'], id: '9'));

        $expected = '{"channel":"orders.42","event":"order.updated","data":{"status":"shipped"},"id":"9"}';
        self::assertSame([$expected], $conn1->sent);
        self::assertSame([$expected], $conn2->sent);

        $broadcaster->disconnect($id1, close: true);
        self::assertTrue($conn1->closed);
        self::assertFalse($adapter->hasConnection($id1));
        self::assertTrue($adapter->hasConnection(102));
    }

    public function testNullBroadcasterAndFakeBroadcasterBehavior(): void
    {
        $null = new NullBroadcaster();
        $msg1 = new BroadcastMessage('orders.1', 'order.paid', ['total' => 50]);
        $msg2 = new BroadcastMessage('orders.2', 'order.shipped', ['carrier' => 'Jadlog']);
        $null->publish($msg1);

        $fake = new FakeBroadcaster();
        $fake->assertNothingBroadcasted();

        $fake->publish($msg1);
        $fake->publish($msg2);

        $fake->assertBroadcasted('order.paid');
        $fake->assertBroadcasted('order.paid', static fn (BroadcastMessage $m): bool => $m->data['total'] === 50);
        $fake->assertNotBroadcasted('order.cancelled');
        $fake->assertBroadcastedOn('orders.1', 'order.paid');
        $fake->assertBroadcastedOn('orders.2');
        $fake->assertBroadcastedTimes('order.paid', 1);
        $fake->assertBroadcastedTimes(2);
        self::assertCount(2, $fake->messages());
        self::assertCount(1, $fake->messages('orders.1'));

        $fake->reset();
        $fake->assertNothingBroadcasted();
    }
}
