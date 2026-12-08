# Filas AWS SQS

O módulo `NeoFramework\QueueSqs` implementa `NeoFramework\Core\Jobs\Interfaces\Client` sobre o protocolo JSON 1.0 da AWS (`application/x-amz-json-1.0`) com assinatura **AWS Signature Version 4 (SigV4)** nativa, sem dependência de `aws/aws-sdk-php`.

## Instalação

```bash
composer require neoframework/queue-sqs
```

## Configuração (`SqsConfig`)

### AWS SQS em produção

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\QueueSqs\SqsConfig;
use NeoFramework\QueueSqs\SqsQueueClient;

$config = new SqsConfig(
    region: 'us-east-1',
    accessKeyId: $awsAccessKeyId,
    secretAccessKey: $awsSecretAccessKey,
    queueUrlPrefix: 'https://sqs.us-east-1.amazonaws.com/123456789012',
    sessionToken: $awsSessionToken, // opcional (credenciais STS)
    visibilityTimeout: 60,
    waitTimeSeconds: 10, // long polling (0 a 20s)
    deadLetterQueueSuffix: '-dlq',
    baseRetryDelaySeconds: 5,
    maxRetryDelaySeconds: 900,
);

$client = new SqsQueueClient($config);
$client->enqueue(new JobEntity(SendInvoiceJob::class, ['invoiceId' => 42]), 'emails');
```

Parâmetros aceitos por `SqsConfig`:

- `region`: região AWS (ex.: `us-east-1`).
- `accessKeyId` / `secretAccessKey` / `sessionToken`: credenciais AWS (marcadas com `#[SensitiveParameter]`).
- `queueUrlPrefix`: prefixo base das filas usado para resolver nomes lógicos em `SqsConfig::queueUrl()`.
- `endpoint`: URL customizada opcional para emuladores ou proxies (ex.: LocalStack/ElasticMQ).
- `visibilityTimeout`: tempo padrão de invisibilidade após `ReceiveMessage`, de `0` a `43200` segundos (padrão `60`).
- `waitTimeSeconds`: tempo de *long polling* em `ReceiveMessage`, de `0` a `20` segundos (padrão `0`).
- `deadLetterQueueSuffix`: sufixo da fila de falhas (`'-dlq'` por padrão; passe `null` ou `''` para desativar).
- `baseRetryDelaySeconds` e `maxRetryDelaySeconds`: base (`5`s) e teto (`900`s) do backoff exponencial em `retry()`, ambos validados entre `0` e `900`.

### LocalStack ou ElasticMQ

Defina `endpoint` para redirecionar as requisições HTTP mantendo `region` e a assinatura SigV4:

```php
$config = new SqsConfig(
    region: 'us-east-1',
    accessKeyId: 'test',
    secretAccessKey: 'test',
    queueUrlPrefix: 'http://localhost:4566/000000000000',
    endpoint: 'http://localhost:4566',
);

$client = new SqsQueueClient($config);
```

## Protocolo, assinatura SigV4 e ciclo de vida

O `SqsQueueClient` aceita `SqsConfig`, um `Psr\Http\Client\ClientInterface` opcional (padrão Guzzle) e um `NeoFramework\Core\RateLimit\ClockInterface` opcional (`SystemClock` por padrão).

- **Assinatura SigV4 (`SqsSigV4Signer`):** envia todas as operações (`SendMessage`, `ReceiveMessage`, `DeleteMessage`, `ChangeMessageVisibility`, `GetQueueAttributes` e `PurgeQueue`) via `POST` com `Content-Type: application/x-amz-json-1.0`, `X-Amz-Target: AmazonSQS.<Action>`, `X-Amz-Date`, `X-Amz-Content-Sha256`, `Authorization` e `X-Amz-Security-Token` (quando informado).
- **`enqueue()` / `scheduleJob()`:** jobs com data futura em `getSchedule()` são despachados com `DelaySeconds` (limitado ao teto de `900` segundos do SQS).
- **`dequeue()` / `markAsCompleted()`:** `dequeue()` solicita 1 mensagem por vez e guarda o `ReceiptHandle` e a URL da fila indexados pelo ID do job (`receiptHandleFor($jobId)`). Ao chamar `markAsCompleted()`, o cliente executa `DeleteMessage` usando esse handle.
- **`lock()` / `unlock()`:** quando há `ReceiptHandle` ativo para o `jobId`, ajusta a visibilidade no SQS via `ChangeMessageVisibility` (`$ttl` limitado a `43200`s em `lock()` e `0` em `unlock()`). Sem `ReceiptHandle`, mantém controle local com TTL via `ClockInterface`.
- **`retry()`:** incrementa (ou aplica) `attempts`, calcula o atraso exponencial `min(900, maxRetryDelaySeconds, baseRetryDelaySeconds * 2^(attempts - 1))`, publica uma nova mensagem via `SendMessage` com `DelaySeconds` e remove a mensagem anterior com `DeleteMessage`.
- **`markAsFailed()`:** quando `deadLetterQueueSuffix` está definido, publica o payload do job acrescido de `failedAt` (ISO-8601 UTC) e `originalQueue` na fila `{queue}{deadLetterQueueSuffix}` e executa `DeleteMessage` na fila de origem.
- **`size()` e `clear()`:** consultam `ApproximateNumberOfMessages` (`GetQueueAttributes`) e executam `PurgeQueue`, respectivamente.
- **Erros (`SqsException`):** respostas HTTP não-2xx, falhas de transporte ou JSON inválido lançam `NeoFramework\QueueSqs\SqsException` expondo `awsCode`, `statusCode` e `responseBody`.

> [!NOTE]
> O AWS SQS limita `DelaySeconds` a **900 segundos (15 minutos)** e não oferece listagem não-destrutiva nem fila agendada separada na API padrão. Por isso, `getJobs()`, `getDueJobs()` e `migrateScheduledJobs()` retornam `[]` e `0`.

Veja também [Filas e agendamentos](/guide/queues-scheduling) para criar jobs, configurar workers e lidar com retries no Core.
