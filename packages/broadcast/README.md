# NeoFramework Broadcast

Pacote opcional de broadcasting em tempo real para o NeoFramework Core, com suporte a **Mercure / FrankenPHP**, **Redis Pub/Sub + Server-Sent Events (SSE)**, **WebSockets (Swoole e Workerman)**, **autorização de canais por padrão/política (`PolicyRegistry`)**, **registro de presença (`PresenceRegistry`)** e **`FakeBroadcaster`** para testes.

```bash
composer require neoframework/broadcast
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Mercure / FrankenPHP

`MercureBroadcaster` assina JWTs HMAC (`HS256`/`HS384`/`HS512`) via `NeoFramework\Core\Auth\JwtService` (segredo com pelo menos **32 bytes**) com a claim `mercure.publish` e publica atualizações `application/x-www-form-urlencoded` no hub Mercure via PSR-18 (`ClientInterface`). Também gera tokens de assinatura (`mercure.subscribe`) para clientes.

```php
use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\MercureBroadcaster;

$broadcaster = new MercureBroadcaster(
    hubUrl: 'https://localhost/.well-known/mercure',
    publisherJwt: $thirtyTwoByteSecret, // >= 32 bytes exigidos pelo JwtService
);

$broadcaster->publish(new BroadcastMessage(
    channel: 'private-orders.42',
    event: 'order.paid',
    data: ['orderId' => 42, 'total' => 1990],
    id: 'evt-42',
    private: true,
));

$subscriberJwt = $broadcaster->subscriberToken(
    topics: ['private-orders.42'],
    ttlSeconds: 3600,
);
```

## Redis Pub/Sub + Server-Sent Events (SSE)

`RedisSseBroadcaster` publica envelopes JSON em qualquer `PubSubTransportInterface` (`PhpRedisPubSubTransport` com `ext-redis` ou `InMemoryPubSubTransport` para testes) e entrega respostas HTTP `text/event-stream` construídas com `StreamedResponseFactory::eventStream()` e `ServerSentEvent`.

```php
use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\RedisSseBroadcaster;
use NeoFramework\Broadcast\Transports\PhpRedisPubSubTransport;

$transport = PhpRedisPubSubTransport::fromConfig(['host' => '127.0.0.1', 'port' => 6379]);
$broadcaster = new RedisSseBroadcaster($transport);

$broadcaster->publish(new BroadcastMessage(
    channel: 'orders.42',
    event: 'order.shipped',
    data: ['tracking' => 'BR123456'],
));

// Em um controller PSR-7:
$response = $broadcaster->streamResponse(['orders.42'], retryMs: 3000);
```

## WebSockets (Swoole e Workerman)

`WebSocketBroadcaster` gerencia inscrições por canal (`subscribe()`, `unsubscribe()`, `disconnect()`, `subscribers()`) e transmite frames JSON através de `WebSocketServerInterface`, com adapters prontos para `ext-swoole` (`SwooleWebSocketAdapter`) e `workerman/workerman` (`WorkermanWebSocketAdapter`).

```php
use NeoFramework\Broadcast\Adapters\SwooleWebSocketAdapter;
use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\WebSocketBroadcaster;

$broadcaster = new WebSocketBroadcaster(new SwooleWebSocketAdapter($swooleServer));

// No evento onOpen/onMessage do servidor:
$broadcaster->subscribe($fd, 'chat.lobby');

// Publicação para todos os inscritos no canal:
$broadcaster->publish(new BroadcastMessage(
    channel: 'chat.lobby',
    event: 'message.sent',
    data: ['text' => 'Olá!'],
));

// No evento onClose:
$broadcaster->disconnect($fd);
```

## Autorização de canais (`ChannelAuthorizer`)

`ChannelAuthorizer` extrai parâmetros de rotas com suporte automático a prefixos `private-` e `presence-` (ou padrões com prefixo explícito) e integra-se ao `PolicyRegistry` do Core:

```php
use NeoFramework\Broadcast\ChannelAuthorizer;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyRegistry;

$policies = new PolicyRegistry();
$policies->register('orders.view', static fn (IdentityInterface $user, mixed $subject): bool => true);

$authorizer = (new ChannelAuthorizer())
    ->channel('chat.{room}', static function (IdentityInterface $user, array $params): array|bool {
        return ['name' => 'Usuário ' . $user->id(), 'room' => $params['room']];
    })
    ->authorizeWithPolicy('orders.{orderId}', 'orders.view', $policies);

$result = $authorizer->authorize('private-orders.42', $identity);
// $result->authorized === true, $result->params === ['orderId' => '42']
```

## Presença (`PresenceRegistry`)

`PresenceRegistry` mantém membros ativos por canal com TTL via `InMemoryPresenceStore` ou `RedisPresenceStore` (`ext-redis`):

```php
use NeoFramework\Broadcast\PresenceRegistry;
use NeoFramework\Broadcast\Stores\InMemoryPresenceStore;

$presence = new PresenceRegistry(new InMemoryPresenceStore(), ttlSeconds: 300);

$presence->join('presence-chat.lobby', $identity, ['name' => 'Diogo']);
$members = $presence->members('presence-chat.lobby');
$count = $presence->count('presence-chat.lobby');
$presence->leave('presence-chat.lobby', $identity->id());
```

## Testes com `FakeBroadcaster`

```php
use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\Testing\FakeBroadcaster;

$fake = new FakeBroadcaster();
$fake->publish(new BroadcastMessage('orders.42', 'order.paid', ['total' => 100]));

$fake->assertBroadcasted('order.paid');
$fake->assertBroadcastedOn('orders.42', 'order.paid');
$fake->assertBroadcastedTimes('order.paid', 1);
```
