# Notificações

O módulo `NeoFramework\Notifications` implementa um sistema de notificações multicanal (`mail`, `database`, `webhook`, `sms` e `webpush`) com despacho síncrono ou assíncrono via fila, eventos PSR-14 e `FakeNotifier` para testes.

## Instalação

```bash
composer require neoframework/notifications
```

O pacote instala `guzzlehttp/guzzle`, `guzzlehttp/psr7` e as interfaces PSR-18 / PSR-7 / PSR-14. A extensão `ext-pdo` é necessária apenas se você utilizar `DatabaseChannel`.

## Configuração e envio (`Notifier`)

Registre os canais no `Notifier` (que implementa `NotifierInterface`) e envie qualquer `NotificationInterface` para entidades que implementem `NotifiableInterface`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Notifications\Channels\{
    DatabaseChannel,
    HttpWebPushTransport,
    MailChannel,
    SmsChannel,
    TwilioSmsTransport,
    WebhookChannel,
    WebPushChannel,
};
use NeoFramework\Notifications\Notifier;

$database = new DatabaseChannel($pdo);
$database->ensureSchema(); // cria a tabela neo_notifications (pgsql, mysql ou sqlite)

$notifier = (new Notifier(dispatcher: $dispatcher, queue: $queueClient))
    ->registerChannel('mail', new MailChannel($mailer))
    ->registerChannel('database', $database)
    ->registerChannel('webhook', new WebhookChannel())
    ->registerChannel('sms', new SmsChannel(new TwilioSmsTransport($sid, $token, $from)))
    ->registerChannel('webpush', new WebPushChannel(new HttpWebPushTransport()));

$notifier->send($user, new OrderPaidNotification($orderId));
```

Se `$queue` for omitido no construtor do `Notifier`, notificações assíncronas usam `QueueManager::getInstance()->getClient()`. Para ignorar o enfileiramento e entregar imediatamente em canais específicos, chame `$notifier->sendNow($user, $notification, ['mail'])`.

## Canais e mensagens incluídos

| Canal | Classe | Método na notificação | Mensagem | Roteamento em `routeNotificationFor()` |
|---|---|---|---|---|
| `mail` | `MailChannel` | `toMail($notifiable)` | `MailMessage` | String e-mail, `['email', 'Nome']`, `['email' => ..., 'name' => ...]` ou lista |
| `database` | `DatabaseChannel` | `toDatabase($notifiable)` | `DatabaseMessage` | ID alternativo (ou usa `notifiableId()`) |
| `webhook` | `WebhookChannel` | `toWebhook($notifiable)` | `WebhookMessage` | URL do webhook (quando `$message->url` está vazio) |
| `sms` | `SmsChannel` | `toSms($notifiable)` | `SmsMessage` | Número destino (quando `$message->to` está vazio) |
| `webpush` | `WebPushChannel` | `toWebPush($notifiable)` | `WebPushMessage` | URL de endpoint, array com `'endpoint'` ou lista de assinaturas |

### Builders de mensagens e transportes

- **`MailMessage`:** `MailMessage::text($subject, $body)` e `MailMessage::html($subject, $body)`, com encadeamento imutável `from()`, `withCc()` e `withBcc()`. Pode usar qualquer `MailerInterface` do Core ou de [Transportes HTTP de E-mail](/modules/mailer-transports).
- **`DatabaseChannel`:** além de `send()`, oferece `unread(string $notifiableId, int $limit = 50)`, `allFor(string $notifiableId, int $limit = 50)`, `markAsRead(string $id, string $notifiableId)` e `markAllAsRead(string $notifiableId)`. Aceita `ClockInterface` e nome de tabela customizado (padrão `neo_notifications`).
- **`WebhookMessage`:** inclui factories prontas `WebhookMessage::slack($webhookUrl, $text, $blocks)`, `WebhookMessage::discord($webhookUrl, $content, $embeds)` e `WebhookMessage::telegram($botToken, $chatId, $text, $parseMode = 'HTML')`, além de `withHeaders()`.
- **`SmsChannel`:** aceita qualquer `SmsTransportInterface`, com implementações prontas `TwilioSmsTransport` e `WebhookSmsTransport` via PSR-18.
- **`WebPushChannel`:** aceita qualquer `WebPushTransportInterface`, com `HttpWebPushTransport(?ClientInterface $httpClient = null, ?string $gatewayUrl = null, array $defaultHeaders = [])` para envio direto ao endpoint ou via gateway Web Push.

## Enfileiramento com `ShouldQueueInterface`

Notificações que implementam `ShouldQueueInterface` são despachadas automaticamente pelo `Notifier::send()` como `SendNotificationJob` (usando `enqueue()` ou `scheduleJob()` quando `delaySeconds() > 0`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Notifications\Contracts\{NotifiableInterface, ShouldQueueInterface};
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
```

No bootstrap do worker de filas, registre como o `SendNotificationJob` resolve o `NotifierInterface`:

```php
SendNotificationJob::setNotifierResolver(static fn () => $notifier);
```

> [!NOTE]
> Se a classe da notificação definir o método estático opcional `fromQueuePayload(array $payload)`, `SendNotificationJob` o utiliza na reconstrução; caso contrário, instancia a classe com os parâmetros de `toQueuePayload()` via reflection.

## Eventos PSR-14 e testes (`FakeNotifier`)

Durante a entrega síncrona (`sendNow`), o `Notifier` despacha `NotificationSending`, `NotificationSent` (com `$durationMs`) e `NotificationFailed` (com `$exception` e `$durationMs`). Falhas lançam `NeoFramework\Notifications\Exceptions\NotificationException`.

Em testes, substitua `NotifierInterface` por `FakeNotifier`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Notifications\Testing\FakeNotifier;

$fake = new FakeNotifier();
$fake->send($user, new WelcomeNotification('Diogo'));

$fake->assertSentTo($user, WelcomeNotification::class);
$fake->assertSentTimes(WelcomeNotification::class, 1);
$fake->assertNotSentTo($otherUser, WelcomeNotification::class);
```

Veja também [Filas e agendamentos](/guide/queues-scheduling) e [Eventos](/operations/events).
