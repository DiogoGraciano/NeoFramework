# Filas AMQP (RabbitMQ)

O módulo `NeoFramework\QueueAmqp` implementa o driver de filas AMQP/RabbitMQ compatível com `NeoFramework\Core\Jobs\Interfaces\Client`, declarando automaticamente topologia com Dead-Letter Exchange (DLX), filas de retry com TTL exponencial por mensagem, adapters para `php-amqplib` e `ext-amqp`, além de `InMemoryAmqpChannel` para testes.

## Instalação

```bash
composer require neoframework/queue-amqp
```

Instale também o transporte AMQP de sua preferência:

- **PHP puro (`PhpAmqpLibChannelAdapter`):** `composer require php-amqplib/php-amqplib`
- **Extensão nativa C (`ExtAmqpChannelAdapter`):** habilite `ext-amqp` (`librabbitmq`)

## Topologia automática (DLX + TTL Retry)

Ao operar qualquer fila `<queue>`, o `AmqpQueueClient` declara a topologia completa uma única vez por instância:

- **Exchanges `direct`:** `neo.jobs` (principal), `neo.jobs.dlx` (dead-letter) e `neo.jobs.retry` (atraso/retry) — todos configuráveis em `AmqpConfig`.
- **Fila principal `<queue>`:** vinculada a `neo.jobs` (`routingKey = <queue>`), configurada com `x-dead-letter-exchange => neo.jobs.dlx` e `x-dead-letter-routing-key => <queue>.dlq`.
- **Dead-letter queue `<queue>.dlq`:** vinculada a `neo.jobs.dlx` (`routingKey = <queue>.dlq`), recebendo mensagens falhadas via `nack(..., requeue: false)` ou `markAsFailed()`.
- **Fila de retry/agendamento `<queue>.retry`:** vinculada a `neo.jobs.retry` (`routingKey = <queue>.retry`), configurada com `x-dead-letter-exchange => neo.jobs` e `x-dead-letter-routing-key => <queue>`, recebendo jobs com `expiration` por mensagem (backoff exponencial `baseRetryDelayMs * 2^(attempt-1)` limitado a `maxRetryDelayMs`, ou agendamento futuro via `scheduleJob()`).

Cada mensagem publicada inclui automaticamente os headers `x-job-id`, `x-job-class` e `x-queue` (além de `x-retry-attempt`, `x-scheduled-at` ou `x-error` quando aplicável).

## Uso com `PhpAmqpLibChannelAdapter`

```php
<?php
declare(strict_types=1);

use NeoFramework\QueueAmqp\{AmqpConfig, AmqpQueueClient, PhpAmqpLibChannelAdapter};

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
<?php
declare(strict_types=1);

use NeoFramework\QueueAmqp\{AmqpConfig, AmqpQueueClient, ExtAmqpChannelAdapter};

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

> [!NOTE]
> Ambos os adapters implementam `AmqpChannelInterface` dinamicamente sem acoplar estaticamente à extensão ou biblioteca em tempo de carregamento. Falhas de conexão, protocolo ou decodificação lançam `NeoFramework\QueueAmqp\AmqpException`. Nos adapters de RabbitMQ ao vivo, `peek()` retorna `[]` porque o consumo real ocorre via `basic_get` / `get()` em `dequeue()`.

## Testes determinísticos com `InMemoryAmqpChannel`

`InMemoryAmqpChannel` simula exchanges (`direct`, `fanout`, `topic`, `headers`), bindings, delivery tags, `ack()` / `nack()`, dead-lettering e expiração por TTL controlada por `ClockInterface` / [`FakeClock`](/operations/testing#fakes-oficiais), sem exigir RabbitMQ rodando:

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\QueueAmqp\{AmqpConfig, AmqpQueueClient, InMemoryAmqpChannel};

$clock = new FakeClock(1_000);
$channel = new InMemoryAmqpChannel($clock);
$client = new AmqpQueueClient($channel, new AmqpConfig(), $clock);

$job = new JobEntity('App\\Jobs\\SendInvoice', ['invoiceId' => 42]);
$client->enqueue($job, 'emails');

$dequeued = $client->dequeue('emails');
$client->retry($dequeued, 'emails'); // publica em emails.retry com expirationMs = 1000

$clock->advance(1);
$retried = $client->dequeue('emails'); // expirado e reencaminhado via DLX para 'emails'
$client->markAsCompleted($retried, 'sent');
```

Veja também [Filas e agendamentos](/guide/queues-scheduling) e [Filas em Banco (PDO)](/modules/queue-database).
