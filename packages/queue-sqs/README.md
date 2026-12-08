# NeoFramework Queue SQS

Adapter opcional de filas **AWS SQS** para o NeoFramework Core, implementando `NeoFramework\Core\Jobs\Interfaces\Client` sobre o protocolo JSON 1.0 (`application/x-amz-json-1.0`) com assinatura **AWS Signature Version 4 (SigV4)** nativa, sem dependência de `aws/aws-sdk-php`.

```bash
composer require neoframework/queue-sqs
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Protocolo JSON e assinatura SigV4 nativa

Todas as operações (`SendMessage`, `ReceiveMessage`, `DeleteMessage`, `ChangeMessageVisibility`, `GetQueueAttributes` e `PurgeQueue`) são enviadas via `POST` com `Content-Type: application/x-amz-json-1.0` e `X-Amz-Target: AmazonSQS.<Action>`.

O `SqsSigV4Signer` calcula a assinatura HMAC-SHA256 para o serviço `sqs` com `X-Amz-Date`, `X-Amz-Content-Sha256`, `X-Amz-Target`, `Authorization` e `X-Amz-Security-Token` (opcional para credenciais temporárias STS), usando `ClockInterface` para permitir testes determinísticos com `FakeClock`.

## Configuração (`SqsConfig`)

### AWS SQS em produção

```php
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\QueueSqs\SqsConfig;
use NeoFramework\QueueSqs\SqsQueueClient;

$config = new SqsConfig(
    region: 'us-east-1',
    accessKeyId: $awsAccessKeyId,
    secretAccessKey: $awsSecretAccessKey,
    queueUrlPrefix: 'https://sqs.us-east-1.amazonaws.com/123456789012',
    sessionToken: $awsSessionToken, // opcional (STS)
    visibilityTimeout: 60,
    waitTimeSeconds: 10, // long polling (0 a 20s)
    deadLetterQueueSuffix: '-dlq',
    baseRetryDelaySeconds: 5,
    maxRetryDelaySeconds: 900,
);

$client = new SqsQueueClient($config);
$client->enqueue(new JobEntity(SendInvoiceJob::class, ['invoiceId' => 42]), 'emails');
```

### LocalStack ou ElasticMQ (endpoint customizado)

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

## Consumo, visibilidade, DLQ e backoff exponencial

- **`dequeue()` / `markAsCompleted()`**: o `SqsQueueClient` rastreia o `ReceiptHandle` e a URL da fila por `jobId` durante o processamento para executar `DeleteMessage` ao concluir.
- **`lock()` / `unlock()`**: quando o job possui `ReceiptHandle` ativo, ajusta a visibilidade no SQS via `ChangeMessageVisibility` (`$ttl` no lock e `0` no unlock). Para IDs sem `ReceiptHandle`, mantém controle local com TTL via `ClockInterface`.
- **`retry()`**: incrementa (ou aplica) `attempts`, calcula o atraso exponencial `min(900, maxRetryDelaySeconds, baseRetryDelaySeconds * 2^(attempts - 1))`, reenvia via `SendMessage` com `DelaySeconds` e remove o `ReceiptHandle` anterior.
- **`markAsFailed()`**: quando `deadLetterQueueSuffix` está configurado (padrão `'-dlq'`), publica o JSON do job acrescido de metadados de falha (`failedAt` e `originalQueue`) na fila `{queue}{deadLetterQueueSuffix}` e executa `DeleteMessage` na fila de origem.
- **`scheduleJob()`**: calcula `DelaySeconds` limitado ao teto de `900` segundos do SQS.
- **Limitações nativas do SQS**: o SQS não oferece listagem não-destrutiva nem fila agendada local separada; por isso `getJobs()`, `getDueJobs()` e `migrateScheduledJobs()` retornam `[]` e `0`.
