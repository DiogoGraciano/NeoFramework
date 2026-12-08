# NeoFramework Queue AMQP

Driver opcional de filas AMQP/RabbitMQ para o NeoFramework Core, com declaração automática de topologia DLX + filas de retry com TTL exponencial, compatível com `php-amqplib/php-amqplib`, extensão nativa `ext-amqp` e `InMemoryAmqpChannel` para testes.

```bash
composer require neoframework/queue-amqp
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Topologia automática (DLX + TTL Retry)

Ao operar qualquer fila `<queue>`, o `AmqpQueueClient` declara automaticamente a topologia uma única vez:

- **Exchanges `direct`**: `neo.jobs` (principal), `neo.jobs.dlx` (dead-letter) e `neo.jobs.retry` (atraso/retry).
- **Fila principal `<queue>`**: vinculada a `neo.jobs` (`routingKey = <queue>`), configurada com `x-dead-letter-exchange => neo.jobs.dlx` e `x-dead-letter-routing-key => <queue>.dlq`.
- **Dead-letter queue `<queue>.dlq`**: vinculada a `neo.jobs.dlx` (`routingKey = <queue>.dlq`), recebe jobs falhados via `nack(..., requeue: false)` ou `markAsFailed()`.
- **Fila de retry/agendamento `<queue>.retry`**: vinculada a `neo.jobs.retry` (`routingKey = <queue>.retry`), configurada com `x-dead-letter-exchange => neo.jobs` e `x-dead-letter-routing-key => <queue>`, recebendo mensagens com `expiration` por mensagem (backoff exponencial ou agendamento futuro).

## Uso com `PhpAmqpLibChannelAdapter`

```php
use NeoFramework\QueueAmqp\AmqpConfig;
use NeoFramework\QueueAmqp\AmqpQueueClient;
use NeoFramework\QueueAmqp\PhpAmqpLibChannelAdapter;

$config = new AmqpConfig(
    exchange: 'neo.jobs',
    deadLetterExchange: 'neo.jobs.dlx',
    retryExchange: 'neo.jobs.retry',
    prefetchCount: 1,
    baseRetryDelayMs: 1000,
    maxRetryDelayMs: 300000,
    durable: true,
);

$channel = PhpAmqpLibChannelAdapter::connect(
    host: '127.0.0.1',
    port: 5672,
    user: 'guest',
    password: 'guest',
    vhost: '/',
    config: $config,
);

$client = new AmqpQueueClient($channel, $config);
```

## Uso com `ExtAmqpChannelAdapter`

```php
use NeoFramework\QueueAmqp\AmqpConfig;
use NeoFramework\QueueAmqp\AmqpQueueClient;
use NeoFramework\QueueAmqp\ExtAmqpChannelAdapter;

$config = new AmqpConfig();

$channel = ExtAmqpChannelAdapter::connect([
    'host' => '127.0.0.1',
    'port' => 5672,
    'login' => 'guest',
    'password' => 'guest',
    'vhost' => '/',
], $config);

$client = new AmqpQueueClient($channel, $config);
```

## Testes determinísticos com `InMemoryAmqpChannel`

`InMemoryAmqpChannel` simula exchanges, bindings, delivery tags, `ack`/`nack`, dead-lettering e expiração por TTL controlada por `ClockInterface`/`FakeClock`, sem exigir RabbitMQ em execução:

```php
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\QueueAmqp\AmqpConfig;
use NeoFramework\QueueAmqp\AmqpQueueClient;
use NeoFramework\QueueAmqp\InMemoryAmqpChannel;

$clock = new FakeClock(1_000);
$channel = new InMemoryAmqpChannel($clock);
$client = new AmqpQueueClient($channel, new AmqpConfig(), $clock);

$job = new JobEntity('App\\Jobs\\SendInvoice', ['invoiceId' => 42]);
$client->enqueue($job, 'emails');

$dequeued = $client->dequeue('emails');
$client->retry($dequeued, 'emails'); // agenda em emails.retry com expirationMs = 1000

$clock->advance(1);
$retried = $client->dequeue('emails'); // redelivered automaticamente via DLX
$client->markAsCompleted($retried, 'sent');
```
