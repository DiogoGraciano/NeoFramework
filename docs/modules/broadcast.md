# Broadcasting (SSE, Mercure e WebSockets)

O módulo `NeoFramework\Broadcast` fornece publicação de eventos em tempo real sobre o contrato `BroadcasterInterface` com suporte a **Mercure / FrankenPHP**, **Redis Pub/Sub + Server-Sent Events (SSE)**, **WebSockets (Swoole e Workerman)**, autorização de canais (`ChannelAuthorizer`), presença (`PresenceRegistry`) e `FakeBroadcaster` para testes.

## Instalação

```bash
composer require neoframework/broadcast
```

Extensões ou pacotes opcionais conforme o driver utilizado:

- `ext-redis`: necessário para `PhpRedisPubSubTransport` e `RedisPresenceStore`.
- `ext-swoole`: necessário para `SwooleWebSocketAdapter`.
- `workerman/workerman`: necessário para `WorkermanWebSocketAdapter`.

## Mensagens e canais

Cada publicação utiliza `BroadcastMessage` e classifica o canal via `Channel` / `ChannelType` (`Public`, `Private`, `Presence`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\Channel;

$channel = Channel::private('orders.42'); // 'private-orders.42' (ChannelType::Private)
$presence = Channel::presence('chat.lobby'); // 'presence-chat.lobby' (ChannelType::Presence)

$message = new BroadcastMessage(
    channel: $channel->name,
    event: 'order.paid',
    data: ['orderId' => 42, 'total' => 1990],
    id: 'evt-42',
    private: false, // isPrivate() retorna true automaticamente para prefixos private- e presence-
);
```

Canais sem prefixo `private-` ou `presence-` são tratados como públicos, salvo quando `private: true` é passado explicitamente ao `BroadcastMessage`.

## Drivers disponíveis

### Mercure / FrankenPHP (`MercureBroadcaster`)

`MercureBroadcaster` assina JWTs HMAC (`JwtService`) usando um segredo de pelo menos **32 bytes** (ou uma instância já configurada de `NeoFramework\Core\Auth\JwtService`), envia publicações `application/x-www-form-urlencoded` ao hub via PSR-18 (`ClientInterface`) e emite tokens de assinatura (`mercure.subscribe`) para os clientes:

```php
<?php
declare(strict_types=1);

use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\MercureBroadcaster;

$broadcaster = new MercureBroadcaster(
    hubUrl: 'https://localhost/.well-known/mercure',
    publisherJwt: $thirtyTwoByteSecret, // segredo >= 32 bytes ou JwtService
    subscriberJwt: null, // reutiliza $publisherJwt quando null
    defaultPublishTopics: null, // padrão: usa [$message->channel]
    publisherTokenTtlSeconds: 60,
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

### Redis Pub/Sub + Server-Sent Events (`RedisSseBroadcaster`)

`RedisSseBroadcaster` publica envelopes JSON em qualquer `PubSubTransportInterface` (`PhpRedisPubSubTransport` com `ext-redis` ou `InMemoryPubSubTransport` em testes) e expõe respostas HTTP `text/event-stream` via `StreamedResponseFactory::eventStream()` e `ServerSentEvent`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\RedisSseBroadcaster;
use NeoFramework\Broadcast\Transports\PhpRedisPubSubTransport;

$transport = PhpRedisPubSubTransport::fromConfig([
    'host' => '127.0.0.1',
    'port' => 6379,
    'prefix' => 'app:',
    'poll_timeout' => 1,
]);

$broadcaster = new RedisSseBroadcaster($transport, pollLimit: 100);

$broadcaster->publish(new BroadcastMessage(
    channel: 'orders.42',
    event: 'order.shipped',
    data: ['tracking' => 'BR123456'],
));

// Em um controller PSR-7:
$response = $broadcaster->streamResponse(
    channels: ['orders.42'],
    retryMs: 3000,
    until: static fn (int $emitted, int $polls): bool => $polls >= 10, // opcional
);
```

> [!NOTE]
> Quando o parâmetro `$until` de `streamResponse()` é `null`, o gerador drena as mensagens disponíveis até `poll()` retornar vazio. Em conexões SSE contínuas, passe uma condição de parada ou limite de polls para controlar o ciclo de vida da conexão no worker.

### WebSockets (`WebSocketBroadcaster`)

`WebSocketBroadcaster` gerencia inscrições por canal (`subscribe()`, `unsubscribe()`, `disconnect()`, `subscribers()`, `channelsFor()`) sobre `WebSocketServerInterface`, com adapters para **Swoole** (`SwooleWebSocketAdapter`) e **Workerman** (`WorkermanWebSocketAdapter`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Broadcast\Adapters\SwooleWebSocketAdapter;
use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\WebSocketBroadcaster;

$broadcaster = new WebSocketBroadcaster(new SwooleWebSocketAdapter($swooleServer));

// No handler onOpen / onMessage do servidor:
$broadcaster->subscribe($fd, 'chat.lobby');

// Entrega para todos os inscritos no canal (desconecta fds mortos automaticamente):
$broadcaster->publish(new BroadcastMessage(
    channel: 'chat.lobby',
    event: 'message.sent',
    data: ['text' => 'Olá!'],
));

// No handler onClose (opcionalmente fecha a conexão com close: true):
$broadcaster->disconnect($fd);
```

Com Workerman, instancie `new WorkermanWebSocketAdapter($worker)` e registre/remova conexões nos callbacks `onWebSocketConnect` e `onClose` via `registerConnection($connection)` e `unregisterConnection($id)`.

Para desabilitar entregas sem alterar código de domínio (ex.: scripts CLI ou ambientes locais), utilize `NeoFramework\Broadcast\NullBroadcaster`.

## Autorização de canais (`ChannelAuthorizer`)

`ChannelAuthorizer` faz o *matching* de padrões parametrizados (ex.: `orders.{orderId}`), reconhece automaticamente os prefixos `private-` e `presence-` (a menos que o padrão declare o prefixo explicitamente) e integra-se ao `PolicyRegistry`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Broadcast\ChannelAuthorizer;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyRegistry;

$policies = new PolicyRegistry();
$policies->register(
    'orders.view',
    static fn (IdentityInterface $user, mixed $subject): bool => true,
);

$authorizer = (new ChannelAuthorizer(allowUnmatchedPublic: false))
    ->channel('chat.{room}', static function (IdentityInterface $user, array $params): array|bool {
        return ['name' => 'Usuário ' . $user->id(), 'room' => $params['room']];
    })
    ->authorizeWithPolicy('orders.{orderId}', 'orders.view', $policies);

$result = $authorizer->authorize('private-orders.42', $identity);
// $result->authorized === true, $result->params === ['orderId' => '42']
```

Use `check()` para inspecionar `AuthorizationResult` sem exceção, `allows()` para obter `bool`, ou `authorize()`, que lança `BroadcastException` quando negado.

## Presença (`PresenceRegistry`)

`PresenceRegistry` acompanha identidades conectadas por canal com expiração por TTL usando `InMemoryPresenceStore` (padrão) ou `RedisPresenceStore` (`ext-redis`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Broadcast\PresenceRegistry;
use NeoFramework\Broadcast\Stores\RedisPresenceStore;

$store = RedisPresenceStore::fromConfig(['host' => '127.0.0.1', 'port' => 6379]);
$presence = new PresenceRegistry($store, ttlSeconds: 300);

$member = $presence->join('presence-chat.lobby', $identity, ['name' => 'Diogo']);
$members = $presence->members('presence-chat.lobby'); // list<PresenceMember>
$count = $presence->count('presence-chat.lobby');
$presence->leave('presence-chat.lobby', $identity->id());
```

## Testes com `FakeBroadcaster`

Em testes unitários e de integração, substitua o broadcaster por `NeoFramework\Broadcast\Testing\FakeBroadcaster`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Broadcast\BroadcastMessage;
use NeoFramework\Broadcast\Testing\FakeBroadcaster;

$fake = new FakeBroadcaster();
$fake->publish(new BroadcastMessage('orders.42', 'order.paid', ['total' => 100]));

$fake->assertBroadcasted('order.paid');
$fake->assertBroadcastedOn('orders.42', 'order.paid');
$fake->assertBroadcastedTimes('order.paid', 1);
```

Estão disponíveis também `assertNotBroadcasted()`, `assertNothingBroadcasted()`, `messages()` e `reset()`.

Veja também [Respostas e streaming](/reference/responses), [Autenticação e autorização](/reference/auth), [Runtimes persistentes](/operations/runtimes) e [Testes e fakes](/operations/testing).
