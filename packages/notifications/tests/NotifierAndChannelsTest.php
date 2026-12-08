<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Tests;

use GuzzleHttp\Psr7\Response;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Core\Testing\FakeDispatcher;
use NeoFramework\Core\Testing\FakeMailer;
use NeoFramework\Notifications\Channels\DatabaseChannel;
use NeoFramework\Notifications\Channels\HttpWebPushTransport;
use NeoFramework\Notifications\Channels\MailChannel;
use NeoFramework\Notifications\Channels\SmsChannel;
use NeoFramework\Notifications\Channels\TwilioSmsTransport;
use NeoFramework\Notifications\Channels\WebhookChannel;
use NeoFramework\Notifications\Channels\WebhookSmsTransport;
use NeoFramework\Notifications\Channels\WebPushChannel;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Events\NotificationFailed;
use NeoFramework\Notifications\Events\NotificationSending;
use NeoFramework\Notifications\Events\NotificationSent;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\DatabaseMessage;
use NeoFramework\Notifications\Messages\MailMessage;
use NeoFramework\Notifications\Messages\SmsMessage;
use NeoFramework\Notifications\Messages\WebhookMessage;
use NeoFramework\Notifications\Messages\WebPushMessage;
use NeoFramework\Notifications\Notifier;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;

final class NotifierAndChannelsTest extends TestCase
{
    #[DataProvider('mailRoutesProvider')]
    public function testMailChannelSendsMessageWithResolvedRecipients(mixed $route, string $expectedAddress): void
    {
        $mailer = new FakeMailer();
        $dispatcher = new FakeDispatcher();
        $notifier = (new Notifier(dispatcher: $dispatcher))
            ->registerChannel('mail', new MailChannel($mailer));

        $notifiable = new TestNotifiable('user-1', ['mail' => $route]);
        $notification = new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['mail'];
            }

            public function toMail(NotifiableInterface $notifiable): MailMessage
            {
                return MailMessage::html('Fatura disponível', '<p>Olá!</p>')
                    ->from('noreply@neo.test', 'NeoFramework')
                    ->withCc('cc@neo.test')
                    ->withBcc('bcc@neo.test');
            }
        };

        $notifier->send($notifiable, $notification);

        $mailer->assertSentTimes(1);
        $mailer->assertSentTo($expectedAddress);

        $sent = $mailer->sent()[0];
        self::assertSame('Fatura disponível', $sent['subject']);
        self::assertSame('<p>Olá!</p>', $sent['body']);
        self::assertTrue($sent['html']);
        self::assertSame(['noreply@neo.test', 'NeoFramework'], $sent['from']);
        self::assertSame(['cc@neo.test'], $sent['cc']);
        self::assertSame(['bcc@neo.test'], $sent['bcc']);

        $dispatcher->assertDispatchedTimes(NotificationSending::class, 1);
        $dispatcher->assertDispatchedTimes(NotificationSent::class, 1);
        $dispatcher->assertNotDispatched(NotificationFailed::class);
    }

    /**
     * @return iterable<string,array{0:mixed,1:string}>
     */
    public static function mailRoutesProvider(): iterable
    {
        yield 'single string' => ['alice@neo.test', 'alice@neo.test'];
        yield 'email and name tuple' => [['bob@neo.test', 'Bob'], 'bob@neo.test'];
        yield 'list of addresses' => [['carol@neo.test', 'dave@neo.test'], 'carol@neo.test'];
        yield 'associative email map' => [['eve@neo.test' => 'Eve'], 'eve@neo.test'];
    }

    public function testMailChannelThrowsAndDispatchesFailedEventWhenRouteMissing(): void
    {
        $mailer = new FakeMailer();
        $dispatcher = new FakeDispatcher();
        $notifier = new Notifier(['mail' => new MailChannel($mailer)], $dispatcher);

        $notifiable = new TestNotifiable('user-empty', []);
        $notification = new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['mail'];
            }

            public function toMail(NotifiableInterface $notifiable): MailMessage
            {
                return MailMessage::text('Oi', 'Corpo');
            }
        };

        try {
            $notifier->send($notifiable, $notification);
            self::fail('Expected NotificationException to be thrown.');
        } catch (NotificationException $e) {
            self::assertStringContainsString('No mail recipient resolved', $e->getMessage());
        }

        $mailer->assertNothingSent();
        $dispatcher->assertDispatchedTimes(NotificationSending::class, 1);
        $dispatcher->assertNotDispatched(NotificationSent::class);
        $dispatcher->assertDispatched(
            NotificationFailed::class,
            static fn (NotificationFailed $event): bool => $event->channel === 'mail'
                && $event->exception instanceof NotificationException,
        );
    }

    public function testDatabaseChannelPersistsQueriesAndMarksAsRead(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $clock = new FakeClock(1_700_000_000);

        $channel = new DatabaseChannel($pdo, $clock);
        $channel->ensureSchema();
        $channel->ensureSchema();

        $notifier = new Notifier(['database' => $channel]);
        $userOne = new TestNotifiable('user-1');
        $userTwo = new TestNotifiable('user-2');

        $notifier->send($userOne, new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['database'];
            }

            public function toDatabase(NotifiableInterface $notifiable): DatabaseMessage
            {
                return new DatabaseMessage('order.created', ['order_id' => 10], 'notif-1');
            }
        });

        $clock->advance(10);

        $notifier->send($userOne, new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['database'];
            }

            public function toDatabase(NotifiableInterface $notifiable): DatabaseMessage
            {
                return new DatabaseMessage('order.paid', ['order_id' => 10, 'amount' => 9900]);
            }
        });

        $notifier->send($userTwo, new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['database'];
            }

            public function toDatabase(NotifiableInterface $notifiable): DatabaseMessage
            {
                return new DatabaseMessage('welcome', ['plan' => 'pro'], 'notif-u2');
            }
        });

        $unreadUserOne = $channel->unread('user-1');
        self::assertCount(2, $unreadUserOne);
        self::assertSame('order.paid', $unreadUserOne[0]['type']);
        self::assertSame(['order_id' => 10, 'amount' => 9900], $unreadUserOne[0]['data']);
        self::assertNull($unreadUserOne[0]['read_at']);
        self::assertSame(1_700_000_010, $unreadUserOne[0]['created_at']);
        self::assertSame('notif-1', $unreadUserOne[1]['id']);

        self::assertCount(1, $channel->unread('user-1', limit: 1));

        $clock->advance(5);
        self::assertFalse($channel->markAsRead('notif-1', 'user-2'));
        self::assertTrue($channel->markAsRead('notif-1', 'user-1'));
        self::assertFalse($channel->markAsRead('notif-1', 'user-1'));

        $unreadAfterSingle = $channel->unread('user-1');
        self::assertCount(1, $unreadAfterSingle);
        self::assertSame('order.paid', $unreadAfterSingle[0]['type']);

        $allUserOne = $channel->allFor('user-1');
        self::assertCount(2, $allUserOne);
        self::assertSame(1_700_000_015, $allUserOne[1]['read_at']);

        $clock->advance(5);
        self::assertSame(1, $channel->markAllAsRead('user-1'));
        self::assertSame(0, $channel->markAllAsRead('user-1'));
        self::assertSame([], $channel->unread('user-1'));
        self::assertCount(1, $channel->unread('user-2'));
    }

    public function testDatabaseChannelGeneratesPortableSchemaStatements(): void
    {
        $pgsql = DatabaseChannel::schemaStatements('pgsql');
        $mysql = DatabaseChannel::schemaStatements('mysql');
        $sqlite = DatabaseChannel::schemaStatements('sqlite');

        self::assertCount(2, $pgsql);
        self::assertStringContainsString('JSONB NOT NULL', $pgsql[0]);
        self::assertStringContainsString('CREATE INDEX IF NOT EXISTS', $pgsql[1]);

        self::assertCount(1, $mysql);
        self::assertStringContainsString('JSON NOT NULL', $mysql[0]);
        self::assertStringContainsString('ENGINE=InnoDB', $mysql[0]);

        self::assertCount(2, $sqlite);
        self::assertStringContainsString('INTEGER NOT NULL', $sqlite[0]);
    }

    public function testWebhookChannelSendsSlackDiscordAndTelegramPayloads(): void
    {
        $httpClient = new StubPsr18Client([
            new Response(200, [], '{"ok":true}'),
            new Response(204),
            new Response(200, [], '{"ok":true}'),
        ]);

        $notifier = new Notifier(['webhook' => new WebhookChannel($httpClient)]);
        $target = new TestNotifiable('ops-room');

        $notifier->send($target, new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['webhook'];
            }

            public function toWebhook(NotifiableInterface $notifiable): WebhookMessage
            {
                return WebhookMessage::slack('https://hooks.slack.com/services/T/B/X', 'Deploy ok', [
                    ['type' => 'section', 'text' => ['type' => 'plain_text', 'text' => 'v2.0']],
                ])->withHeaders(['X-Trace' => 'abc']);
            }
        });

        $notifier->send($target, new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['webhook'];
            }

            public function toWebhook(NotifiableInterface $notifiable): WebhookMessage
            {
                return WebhookMessage::discord('https://discord.com/api/webhooks/1/tok', 'Build verde');
            }
        });

        $notifier->send($target, new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['webhook'];
            }

            public function toWebhook(NotifiableInterface $notifiable): WebhookMessage
            {
                return WebhookMessage::telegram('123:ABC', '-10099', '<b>Alerta</b>');
            }
        });

        self::assertCount(3, $httpClient->requests);

        $slackReq = $httpClient->requests[0];
        self::assertSame('POST', $slackReq->getMethod());
        self::assertSame('https://hooks.slack.com/services/T/B/X', (string) $slackReq->getUri());
        self::assertSame('application/json', $slackReq->getHeaderLine('Content-Type'));
        self::assertSame('abc', $slackReq->getHeaderLine('X-Trace'));
        $slackBody = json_decode((string) $slackReq->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Deploy ok', $slackBody['text']);
        self::assertCount(1, $slackBody['blocks']);

        $discordReq = $httpClient->requests[1];
        self::assertSame('https://discord.com/api/webhooks/1/tok', (string) $discordReq->getUri());
        self::assertSame(
            ['content' => 'Build verde'],
            json_decode((string) $discordReq->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );

        $telegramReq = $httpClient->requests[2];
        self::assertSame('https://api.telegram.org/bot123:ABC/sendMessage', (string) $telegramReq->getUri());
        self::assertSame(
            ['chat_id' => '-10099', 'text' => '<b>Alerta</b>', 'parse_mode' => 'HTML'],
            json_decode((string) $telegramReq->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testWebhookChannelThrowsOnHttpErrorStatus(): void
    {
        $httpClient = new StubPsr18Client([new Response(502, [], 'Bad Gateway')]);
        $channel = new WebhookChannel($httpClient);

        $this->expectException(NotificationException::class);
        $this->expectExceptionMessage('HTTP status 502');

        $channel->send(
            new TestNotifiable('ops'),
            new class implements NotificationInterface {
                public function via(NotifiableInterface $notifiable): array
                {
                    return ['webhook'];
                }

                public function toWebhook(NotifiableInterface $notifiable): WebhookMessage
                {
                    return WebhookMessage::slack('https://hooks.slack.com/services/fail', 'Teste');
                }
            },
        );
    }

    public function testSmsChannelSupportsTwilioAndWebhookTransports(): void
    {
        $twilioHttp = new StubPsr18Client([new Response(201, [], '{"sid":"SM123"}')]);
        $twilioChannel = new SmsChannel(new TwilioSmsTransport('AC123', 'token456', '+15550001111', $twilioHttp));

        $notifiable = new TestNotifiable('user-sms', ['sms' => '+5511999998888']);
        $notification = new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['sms'];
            }

            public function toSms(NotifiableInterface $notifiable): SmsMessage
            {
                return new SmsMessage('', 'Código: 4242');
            }
        };

        $twilioChannel->send($notifiable, $notification);

        self::assertCount(1, $twilioHttp->requests);
        $twilioReq = $twilioHttp->requests[0];
        self::assertSame('https://api.twilio.com/2010-04-01/Accounts/AC123/Messages.json', (string) $twilioReq->getUri());
        self::assertSame('Basic ' . base64_encode('AC123:token456'), $twilioReq->getHeaderLine('Authorization'));
        self::assertSame('application/x-www-form-urlencoded', $twilioReq->getHeaderLine('Content-Type'));
        parse_str((string) $twilioReq->getBody(), $form);
        self::assertSame(['To' => '+5511999998888', 'From' => '+15550001111', 'Body' => 'Código: 4242'], $form);

        $webhookHttp = new StubPsr18Client([new Response(200)]);
        $webhookSmsChannel = new SmsChannel(
            new WebhookSmsTransport('https://sms-gw.test/send', 'NeoApp', ['X-Api-Key' => 'k1'], $webhookHttp),
        );
        $webhookSmsChannel->send($notifiable, $notification);

        $webhookReq = $webhookHttp->requests[0];
        self::assertSame('https://sms-gw.test/send', (string) $webhookReq->getUri());
        self::assertSame('k1', $webhookReq->getHeaderLine('X-Api-Key'));
        self::assertSame(
            ['to' => '+5511999998888', 'content' => 'Código: 4242', 'from' => 'NeoApp'],
            json_decode((string) $webhookReq->getBody(), true, 512, JSON_THROW_ON_ERROR),
        );
    }

    public function testWebPushChannelSendsPayloadToSubscriptionsAndThrowsOnClientError(): void
    {
        $httpClient = new StubPsr18Client([
            new Response(201),
            new Response(201),
        ]);

        $channel = new WebPushChannel(new HttpWebPushTransport($httpClient, defaultHeaders: ['Urgency' => 'high']));
        $notifiable = new TestNotifiable('user-push', [
            'webpush' => [
                'https://push.test/device-1',
                ['endpoint' => 'https://push.test/device-2', 'headers' => ['Topic' => 'orders']],
            ],
        ]);

        $notification = new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['webpush'];
            }

            public function toWebPush(NotifiableInterface $notifiable): WebPushMessage
            {
                return new WebPushMessage(
                    title: 'Pedido enviado',
                    body: 'Seu pacote saiu para entrega.',
                    icon: '/icon.png',
                    url: '/orders/42',
                    data: ['order_id' => 42],
                    ttl: 1800,
                );
            }
        };

        $channel->send($notifiable, $notification);

        self::assertCount(2, $httpClient->requests);
        self::assertSame('https://push.test/device-1', (string) $httpClient->requests[0]->getUri());
        self::assertSame('1800', $httpClient->requests[0]->getHeaderLine('TTL'));
        self::assertSame('high', $httpClient->requests[0]->getHeaderLine('Urgency'));

        self::assertSame('https://push.test/device-2', (string) $httpClient->requests[1]->getUri());
        self::assertSame('orders', $httpClient->requests[1]->getHeaderLine('Topic'));

        $payload = json_decode((string) $httpClient->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'title' => 'Pedido enviado',
            'body' => 'Seu pacote saiu para entrega.',
            'icon' => '/icon.png',
            'url' => '/orders/42',
            'data' => ['order_id' => 42],
        ], $payload);

        $failingTransportClient = new StubPsr18Client([
            new class ('Connection reset') extends RuntimeException implements ClientExceptionInterface {},
        ]);
        $failingChannel = new WebPushChannel(new HttpWebPushTransport($failingTransportClient));

        $this->expectException(NotificationException::class);
        $this->expectExceptionMessage('Connection reset');
        $failingChannel->send(new TestNotifiable('u2', ['webpush' => 'https://push.test/fail']), $notification);
    }

    public function testWebPushGatewayModeAndWebhookRouteFallback(): void
    {
        $httpClient = new StubPsr18Client([
            new Response(200),
            new Response(202),
        ]);

        $webhookChannel = new WebhookChannel($httpClient);
        $webhookChannel->send(
            new TestNotifiable('room-1', ['webhook' => 'https://hooks.example.test/custom']),
            new class implements NotificationInterface {
                public function via(NotifiableInterface $notifiable): array
                {
                    return ['webhook'];
                }

                public function toWebhook(NotifiableInterface $notifiable): WebhookMessage
                {
                    return new WebhookMessage('', ['event' => 'ping']);
                }
            },
        );

        $webPushChannel = new WebPushChannel(
            new HttpWebPushTransport($httpClient, gatewayUrl: 'https://push-gateway.test/send'),
        );
        $webPushChannel->send(
            new TestNotifiable('user-gp', ['webpush' => ['endpoint' => 'https://fcm.test/sub/1', 'keys' => ['p256dh' => 'p', 'auth' => 'a']]]),
            new class implements NotificationInterface {
                public function via(NotifiableInterface $notifiable): array
                {
                    return ['webpush'];
                }

                public function toWebPush(NotifiableInterface $notifiable): WebPushMessage
                {
                    return new WebPushMessage('Gateway', 'Mensagem', ttl: 600);
                }
            },
        );

        self::assertCount(2, $httpClient->requests);
        self::assertSame('https://hooks.example.test/custom', (string) $httpClient->requests[0]->getUri());
        self::assertSame('https://push-gateway.test/send', (string) $httpClient->requests[1]->getUri());
        self::assertSame('600', $httpClient->requests[1]->getHeaderLine('TTL'));

        $gatewayBody = json_decode((string) $httpClient->requests[1]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('https://fcm.test/sub/1', $gatewayBody['subscription']['endpoint']);
        self::assertSame('Gateway', $gatewayBody['notification']['title']);
        self::assertSame(600, $gatewayBody['ttl']);
    }

    public function testNotifierDispatchesFailedEventWhenChannelIsNotRegistered(): void
    {
        $dispatcher = new FakeDispatcher();
        $notifier = new Notifier(dispatcher: $dispatcher);

        $notifiable = new TestNotifiable('u-1');
        $notification = new class implements NotificationInterface {
            public function via(NotifiableInterface $notifiable): array
            {
                return ['unknown'];
            }
        };

        try {
            $notifier->send($notifiable, $notification);
            self::fail('Expected NotificationException for unregistered channel.');
        } catch (NotificationException $e) {
            self::assertStringContainsString('not registered', $e->getMessage());
        }

        $dispatcher->assertDispatchedTimes(NotificationSending::class, 1);
        $dispatcher->assertDispatchedTimes(NotificationFailed::class, 1);
        $dispatcher->assertNotDispatched(NotificationSent::class);
    }
}

final class TestNotifiable implements NotifiableInterface
{
    /**
     * @param array<string,mixed> $routes
     */
    public function __construct(
        private readonly string $id,
        private readonly array $routes = [],
    ) {
    }

    public function notifiableId(): string
    {
        return $this->id;
    }

    public function routeNotificationFor(string $channel): mixed
    {
        return $this->routes[$channel] ?? null;
    }
}

final class StubPsr18Client implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param list<ResponseInterface|\Throwable> $responses
     */
    public function __construct(private array $responses)
    {
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;
        $next = array_shift($this->responses);

        if ($next instanceof \Throwable) {
            throw $next;
        }

        return $next ?? new Response(200);
    }
}
