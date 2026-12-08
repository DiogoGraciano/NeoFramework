# NeoFramework Webhooks

Pacote opcional para recebimento seguro (HMAC, proteção anti-replay e middleware PSR-15) e disparo assinado de webhooks com retentativas exponenciais e histórico em PDO para o NeoFramework Core.

```bash
composer require neoframework/webhooks
```

Sugestão opcional: `ext-pdo` é necessária apenas para persistir o histórico de entregas em banco relacional com `PdoDeliveryStore` (PostgreSQL, MySQL ou SQLite).

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Verificação HMAC (Genérico, GitHub e Stripe)

`HmacSignatureVerifier` valida assinaturas em tempo constante via `hash_equals` e janela de tolerância com `ClockInterface`:

```php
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

## Proteção anti-replay

Use `InMemoryReplayGuard` (com expiração via `ClockInterface`) para testes/processos locais ou `CacheReplayGuard` sobre qualquer `Psr\Cache\CacheItemPoolInterface`:

```php
use NeoFramework\Webhooks\Incoming\CacheReplayGuard;
use NeoFramework\Webhooks\Incoming\InMemoryReplayGuard;

$memoryGuard = new InMemoryReplayGuard();
$cacheGuard = new CacheReplayGuard($cachePool); // Psr\Cache\CacheItemPoolInterface
```

## Recebimento e `WebhookMiddleware` (PSR-15)

`WebhookReceiver` verifica assinatura, valida replay, decodifica o JSON e despacha `WebhookReceived` e/ou enfileira `ProcessWebhookJob` em `NeoFramework\Core\Jobs\Interfaces\Client`.

```php
use NeoFramework\Webhooks\Incoming\CacheReplayGuard;
use NeoFramework\Webhooks\Incoming\HmacSignatureVerifier;
use NeoFramework\Webhooks\Incoming\WebhookReceiver;
use NeoFramework\Webhooks\Middleware\WebhookMiddleware;

$receiver = new WebhookReceiver(
    verifier: HmacSignatureVerifier::stripe(),
    replayGuard: new CacheReplayGuard($cachePool),
    dispatcher: $eventDispatcher,
    queue: $queueClient,
    source: 'stripe',
);

$middleware = new WebhookMiddleware(
    receiver: $receiver,
    secret: $stripeWebhookSecret,
    rejectReplaysWithConflict: true, // 409 Conflict em replay (ou false para 200 OK idempotente)
    passToHandler: true,             // true anexa `neoframework.webhook`; false responde 202 Accepted direto
);
```

- Assinatura inválida ou expirada retorna `401 Unauthorized` em JSON.
- Replay detectado retorna `409 Conflict` (ou `200 OK` quando `rejectReplaysWithConflict: false`).
- Payload JSON ausente ou malformado retorna `400 Bad Request` em JSON.
- Quando `passToHandler: true`, o `IncomingWebhook` validado é anexado no atributo `'neoframework.webhook'` antes de chamar `$handler->handle($request)`.

## Disparo de saída (`WebhookDispatcher` e `PdoDeliveryStore`)

`WebhookDispatcher` assina cada entrega com `WebhookSigner` (`X-Webhook-Id`, `X-Webhook-Timestamp` e `X-Webhook-Signature: t=<ts>,v1=<hmac>`), aplica retentativas com backoff exponencial, registra cada tentativa em `DeliveryStoreInterface` e despacha eventos PSR-14 (`WebhookDispatched` ou `WebhookDeliveryFailed`).

```php
use NeoFramework\Webhooks\Outgoing\PdoDeliveryStore;
use NeoFramework\Webhooks\Outgoing\WebhookDispatcher;
use NeoFramework\Webhooks\Outgoing\WebhookSubscription;

$store = new PdoDeliveryStore($pdo);
$store->ensureSchema(); // cria a tabela `neo_webhook_deliveries` (pgsql, mysql ou sqlite)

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
    events: ['invoice.*'],
);

$delivery = $dispatcher->dispatch($subscription, 'invoice.paid', [
    'invoice_id' => 'inv_42',
    'amount' => 9900,
]);

$recentDeliveries = $store->forSubscription('sub_123', limit: 20);
```

## Testes com `FakeWebhookDispatcher`

```php
use NeoFramework\Webhooks\Outgoing\WebhookSubscription;
use NeoFramework\Webhooks\Testing\FakeWebhookDispatcher;

$fake = new FakeWebhookDispatcher();
$subscription = new WebhookSubscription('sub_1', 'https://app.test/hook', 'secret');

$fake->dispatch($subscription, 'order.created', ['order_id' => 99]);

$fake->assertDispatched('order.created', static fn (array $payload): bool => $payload['order_id'] === 99);
$fake->assertDispatchedTo('sub_1', 'order.created');
$fake->assertDispatchedTimes('order.created', 1);
$deliveries = $fake->deliveries();
```
