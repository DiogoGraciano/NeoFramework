# Webhooks

O módulo `NeoFramework\Webhooks` cobre os dois lados do ciclo de webhooks: **recebimento seguro** (verificação HMAC em tempo constante, proteção anti-replay, middleware PSR-15 e job assíncrono) e **disparo assinado de saída** com retentativas exponenciais, histórico em PDO e `FakeWebhookDispatcher` para testes.

## Instalação

```bash
composer require neoframework/webhooks
```

O pacote instala `guzzlehttp/guzzle`, `guzzlehttp/psr7` e as interfaces PSR-18 / PSR-15 / PSR-7 / PSR-6 / PSR-14. A extensão `ext-pdo` é necessária apenas para persistir o histórico de entregas em banco relacional com `PdoDeliveryStore`.

## Recebimento: HMAC, anti-replay e `WebhookMiddleware`

### Verificação HMAC (`HmacSignatureVerifier`)

`HmacSignatureVerifier` valida assinaturas em tempo constante (`hash_equals`) e janela de tolerância de timestamp controlada por `ClockInterface`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Webhooks\Incoming\HmacSignatureVerifier;

// Padrão NeoFramework (`X-Webhook-Signature: t=<ts>,v1=<hmac>`)
$generic = HmacSignatureVerifier::generic(header: 'X-Webhook-Signature', toleranceSeconds: 300);

// GitHub (`X-Hub-Signature-256: sha256=<hmac>`)
$github = HmacSignatureVerifier::github();

// Stripe (`Stripe-Signature: t=<ts>,v1=<hmac>`)
$stripe = HmacSignatureVerifier::stripe(toleranceSeconds: 300);

// Configuração customizada (ex.: SHA-512 em header próprio)
$custom = new HmacSignatureVerifier(
    header: 'X-Partner-Signature',
    format: HmacSignatureVerifier::FORMAT_HEX,
    algorithm: 'sha512',
    prefix: 'sha512=',
    toleranceSeconds: null,
);
```

### Proteção anti-replay (`ReplayGuardInterface`)

- **`InMemoryReplayGuard`:** armazena IDs de entrega em memória com expiração por `ClockInterface` (útil para testes e processo único).
- **`CacheReplayGuard`:** persiste IDs em qualquer `Psr\Cache\CacheItemPoolInterface` (`prefix` padrão `'neoframework_webhook_replay_'`).

### `WebhookReceiver`, `WebhookMiddleware` e `ProcessWebhookJob`

`WebhookReceiver` valida a assinatura, verifica replay, decodifica o JSON em `IncomingWebhook`, despacha `WebhookReceived` via PSR-14 e/ou enfileira `ProcessWebhookJob`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Webhooks\Incoming\{CacheReplayGuard, HmacSignatureVerifier, WebhookReceiver};
use NeoFramework\Webhooks\Middleware\WebhookMiddleware;

$receiver = new WebhookReceiver(
    verifier: HmacSignatureVerifier::stripe(),
    replayGuard: new CacheReplayGuard($cachePool),
    dispatcher: $eventDispatcher,
    queue: $queueClient,
    source: 'stripe',
    queueName: 'webhooks',
    replayTtlSeconds: 3600,
    queueOnly: false,
);

$middleware = new WebhookMiddleware(
    receiver: $receiver,
    secret: $stripeWebhookSecret, // ou Closure(ServerRequestInterface): string para segredos por tenant
    rejectReplaysWithConflict: true,
    passToHandler: true,
);
```

Respostas e atributos do `WebhookMiddleware`:

- **Assinatura ausente, inválida ou expirada:** `401 Unauthorized` (`{"error": "invalid_signature", ...}`).
- **Replay detectado:** `409 Conflict` (`{"error": "replay_detected", ...}`) quando `rejectReplaysWithConflict: true`, ou `200 OK` (`{"status": "duplicate", ...}`) quando `false`.
- **Payload vazio ou JSON inválido:** `400 Bad Request` (`{"error": "invalid_payload", ...}`).
- **Sucesso:** se `passToHandler: true`, anexa o `IncomingWebhook` no atributo `'neoframework.webhook'` (`WebhookMiddleware::WEBHOOK_ATTRIBUTE`) antes de chamar o handler; se `false`, responde diretamente `202 Accepted`.

Ao usar enfileiramento assíncrono, configure o handler e/ou dispatcher no bootstrap do worker de filas:

```php
use NeoFramework\Webhooks\Incoming\IncomingWebhook;
use NeoFramework\Webhooks\Jobs\ProcessWebhookJob;

ProcessWebhookJob::setHandler(static function (IncomingWebhook $webhook): void {
    // Processa $webhook->event e $webhook->payload em background
});
ProcessWebhookJob::setDispatcher($eventDispatcher);
```

## Disparo de saída (`WebhookDispatcher` e `PdoDeliveryStore`)

`WebhookDispatcher` assina cada entrega com `WebhookSigner` (`X-Webhook-Id`, `X-Webhook-Timestamp` e `X-Webhook-Signature: t=<ts>,v1=<hmac>`), aplica retentativas com backoff exponencial (respeitando `Retry-After` em respostas `408`, `429` e `5xx`), registra cada tentativa em `DeliveryStoreInterface` e despacha eventos PSR-14 (`WebhookDispatched` ou `WebhookDeliveryFailed`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Webhooks\Outgoing\{
    PdoDeliveryStore,
    WebhookDispatcher,
    WebhookSubscription,
};

$store = new PdoDeliveryStore($pdo, table: 'neo_webhook_deliveries');
$store->ensureSchema(); // compatível com pgsql, mysql e sqlite

$dispatcher = new WebhookDispatcher(
    store: $store,
    dispatcher: $eventDispatcher,
    maxAttempts: 4,
    baseDelayMs: 250,
    multiplier: 2.0,
    maxDelayMs: 10_000,
);

$subscription = new WebhookSubscription(
    id: 'sub_123',
    url: 'https://cliente.example.com/webhooks',
    secret: $signingSecret,
    events: ['invoice.*'], // aceita wildcards como 'invoice.*' ou '*'
);

$delivery = $dispatcher->dispatch($subscription, 'invoice.paid', [
    'invoice_id' => 'inv_42',
    'amount' => 9900,
]);

// Ou despache para todas as assinaturas compatíveis de uma lista
$deliveries = $dispatcher->dispatchToMatching($subscriptions, 'invoice.paid', ['invoice_id' => 'inv_42']);

// Consultar histórico recente da assinatura
$recent = $store->forSubscription('sub_123', limit: 20);
```

## Testes com `FakeWebhookDispatcher`

```php
<?php
declare(strict_types=1);

use NeoFramework\Webhooks\Outgoing\WebhookSubscription;
use NeoFramework\Webhooks\Testing\FakeWebhookDispatcher;

$fake = new FakeWebhookDispatcher();
$subscription = new WebhookSubscription('sub_1', 'https://app.test/hook', 'secret');

$fake->dispatch($subscription, 'order.created', ['order_id' => 99]);

$fake->assertDispatched('order.created', static fn (array $payload): bool => $payload['order_id'] === 99);
$fake->assertDispatchedTo('sub_1', 'order.created');
$fake->assertDispatchedTimes('order.created', 1);
$fake->assertNotDispatched('order.cancelled');
```

Veja também [Filas e agendamentos](/guide/queues-scheduling), [Eventos](/operations/events) e [Segurança](/guide/security).
