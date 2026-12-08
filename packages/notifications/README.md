# NeoFramework Notifications

Pacote opcional de notificações multicanal para o NeoFramework Core, com suporte aos canais `mail`, `database`, `webhook`, `sms` e `webpush`, enfileiramento assíncrono via `ShouldQueueInterface`, eventos PSR-14 e `FakeNotifier` para testes.

```bash
composer require neoframework/notifications
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Configuração e envio imediato

Registre os canais desejados no `Notifier` e envie notificações implementando `NotificationInterface` para qualquer entidade `NotifiableInterface`:

```php
use NeoFramework\Notifications\Channels\DatabaseChannel;
use NeoFramework\Notifications\Channels\HttpWebPushTransport;
use NeoFramework\Notifications\Channels\MailChannel;
use NeoFramework\Notifications\Channels\SmsChannel;
use NeoFramework\Notifications\Channels\TwilioSmsTransport;
use NeoFramework\Notifications\Channels\WebhookChannel;
use NeoFramework\Notifications\Channels\WebPushChannel;
use NeoFramework\Notifications\Notifier;

$database = new DatabaseChannel($pdo);
$database->ensureSchema();

$notifier = (new Notifier(dispatcher: $dispatcher, queue: $queueClient))
    ->registerChannel('mail', new MailChannel($mailer))
    ->registerChannel('database', $database)
    ->registerChannel('webhook', new WebhookChannel())
    ->registerChannel('sms', new SmsChannel(new TwilioSmsTransport($sid, $token, $from)))
    ->registerChannel('webpush', new WebPushChannel(new HttpWebPushTransport()));

$notifier->send($user, new OrderPaidNotification($orderId));
```

## Canais incluídos

- **`mail` (`MailChannel`)**: envia via `MailerInterface` usando `toMail()` (`MailMessage`) e os destinatários retornados por `routeNotificationFor('mail')`.
- **`database` (`DatabaseChannel`)**: persiste notificações na tabela `neo_notifications` (compatível com PostgreSQL, MySQL/MariaDB e SQLite) usando `ClockInterface`, com consultas `unread()`, `allFor()`, `markAsRead()` e `markAllAsRead()`.
- **`webhook` (`WebhookChannel`)**: envia requisições JSON via cliente HTTP PSR-18 usando `toWebhook()` (`WebhookMessage`), incluindo factories prontas `WebhookMessage::slack()`, `WebhookMessage::discord()` e `WebhookMessage::telegram()`.
- **`sms` (`SmsChannel`)**: delega para `SmsTransportInterface` (`TwilioSmsTransport` ou `WebhookSmsTransport`) via PSR-18 usando `toSms()` (`SmsMessage`).
- **`webpush` (`WebPushChannel`)**: delega para `WebPushTransportInterface` (`HttpWebPushTransport`) via PSR-18 usando `toWebPush()` (`WebPushMessage`) e assinaturas de `routeNotificationFor('webpush')`.

## Enfileiramento com `ShouldQueueInterface`

Notificações que implementam `ShouldQueueInterface` são enfileiradas automaticamente pelo `Notifier::send()` como `SendNotificationJob` (com suporte a fila nomeada via `queueName()` e atraso via `delaySeconds()` / `scheduleJob()`):

```php
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\ShouldQueueInterface;
use NeoFramework\Notifications\Jobs\SendNotificationJob;
use NeoFramework\Notifications\Messages\MailMessage;

final class WelcomeNotification implements ShouldQueueInterface
{
    public function __construct(private readonly string $name) {}

    public function via(NotifiableInterface $notifiable): array
    {
        return ['mail'];
    }

    public function queueName(): string
    {
        return 'notifications';
    }

    public function delaySeconds(): ?int
    {
        return 30;
    }

    public function toQueuePayload(): array
    {
        return ['name' => $this->name];
    }

    public function toMail(NotifiableInterface $notifiable): MailMessage
    {
        return MailMessage::text('Bem-vindo', "Olá, {$this->name}!");
    }
}

// No bootstrap do worker de filas:
SendNotificationJob::setNotifierResolver(static fn () => $notifier);
```

Para forçar entrega síncrona mesmo quando a notificação implementa `ShouldQueueInterface`, utilize `$notifier->sendNow($user, $notification)`.

## Testes com `FakeNotifier`

```php
use NeoFramework\Notifications\Testing\FakeNotifier;

$fake = new FakeNotifier();
$fake->send($user, new WelcomeNotification('Diogo'));

$fake->assertSentTo($user, WelcomeNotification::class);
$fake->assertSentTimes(WelcomeNotification::class, 1);
$fake->assertNotSentTo($otherUser, WelcomeNotification::class);
```
