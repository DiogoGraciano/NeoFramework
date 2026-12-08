# Filas em Banco (PDO)

O módulo `NeoFramework\QueueDatabase` implementa o driver de filas relacional via PDO para **PostgreSQL**, **MySQL/MariaDB** e **SQLite**, com dead-letter queue (DLQ), estratégias de backoff, encadeamento sequencial (`JobChain`) e execução em lote (`JobBatch`).

## Instalação

```bash
composer require neoframework/queue-database
```

O Composer verifica automaticamente a presença da extensão PHP `ext-pdo`.

## `DatabaseQueueClient`

`DatabaseQueueClient` implementa `NeoFramework\Core\Jobs\Interfaces\Client` utilizando transações atômicas (`FOR UPDATE SKIP LOCKED` em PostgreSQL/MySQL e `BEGIN IMMEDIATE` em SQLite) e cria três tabelas portáveis (`neo_jobs`, `neo_failed_jobs` e `neo_job_locks` por padrão):

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\JobProcessor;
use NeoFramework\QueueDatabase\{BackoffStrategy, DatabaseQueueClient};

$client = new DatabaseQueueClient(
    pdo: $pdo,
    backoff: BackoffStrategy::exponential(baseSeconds: 5, multiplier: 2.0, maxSeconds: 300),
);
$client->ensureSchema();

$client->enqueue(new JobEntity(SendInvoiceJob::class, ['invoiceId' => 42]), 'emails');

$processor = new JobProcessor($client);
if (($job = $client->dequeue('emails')) !== null) {
    $processor->processJob($job, 'emails');
}
```

> [!TIP]
> Para gerenciar o schema via migrações em vez de `ensureSchema()`, utilize `DatabaseQueueClient::schemaStatements($driver)` e `PdoBatchStore::schemaStatements($driver)` para obter as instruções DDL exatas de `pgsql`, `mysql` ou `sqlite`.

## Dead-Letter Queue (DLQ)

Jobs marcados como falhos via `markAsFailed()` são gravados na tabela `neo_failed_jobs` e podem ser listados, reprocessados ou descartados:

```php
// Listar falhas recentes (todas as filas ou uma fila específica)
$failed = $client->failedJobs(queue: 'emails', limit: 25);

foreach ($failed as $record) {
    // $record é NeoFramework\QueueDatabase\FailedJobRecord
    $job = $record->toJobEntity();

    // Reenfileira zerando tentativas e erro, removendo o registro da DLQ
    $client->retryFailed($record->id);
}

// Limpar DLQ de uma fila específica (ou null para limpar todas)
$removed = $client->flushFailed('emails');
```

## Estratégias de Backoff (`BackoffStrategy`)

`BackoffStrategy` define o atraso em segundos entre retentativas de um job:

```php
use NeoFramework\QueueDatabase\BackoffStrategy;

$fixed = BackoffStrategy::fixed(seconds: 10);                         // 10s, 10s, 10s
$linear = BackoffStrategy::linear(baseSeconds: 5, maxSeconds: 30);    // 5s, 10s, 15s, 20s, 25s, 30s
$exp = BackoffStrategy::exponential(5, multiplier: 2.0, maxSeconds: 60); // 5s, 10s, 20s, 40s, 60s
```

## Encadeamento sequencial (`JobChain`)

`JobChain` agrupa uma sequência de `JobEntity` para despacho em fila ou execução síncrona com curto-circuito imediato na primeira falha:

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\QueueDatabase\JobChain;

$chain = (new JobChain())
    ->add(new JobEntity(ValidateOrderJob::class, [101]))
    ->add(new JobEntity(ChargePaymentJob::class, [101]), 'payments')
    ->add(new JobEntity(SendReceiptJob::class, [101]), 'emails')
    ->catch(static function (Throwable $e, JobEntity $failedStep, int $stepIndex): void {
        // Tratamento quando uma etapa falha
    });

// Despacho assíncrono no Client configurado
$chain->dispatch($client);

// Ou execução síncrona sequencial (interrompe após falha)
$ok = $chain->runSynchronously();
```

## Lotes de jobs (`JobBatch`)

`JobBatch` coordena múltiplos jobs com acompanhamento de progresso (`BatchState`), cancelamento e callbacks `then()`, `catch()` e `finally()`, usando `InMemoryBatchStore` ou `PdoBatchStore` (tabela `neo_job_batches`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\QueueDatabase\{BatchState, JobBatch};
use NeoFramework\QueueDatabase\Stores\PdoBatchStore;

$store = new PdoBatchStore($pdo);
$store->ensureSchema();

$batch = (new JobBatch($store, $client, name: 'importacao-csv'))
    ->add(new JobEntity(ImportChunkJob::class, ['chunk' => 1]))
    ->add(new JobEntity(ImportChunkJob::class, ['chunk' => 2]))
    ->allowFailures(true)
    ->then(static function (BatchState $state): void {
        // Executado quando todos os jobs terminam sem falhas nem cancelamento
    })
    ->catch(static function (BatchState $state, ?Throwable $e): void {
        // Executado na primeira falha registrada
    })
    ->finally(static function (BatchState $state): void {
        // Executado ao concluir o lote, com ou sem falhas
    });

$state = $batch->dispatch();
```

À medida que cada job do lote termina, os workers reportam sucesso ou falha com `$batch->reportJobSuccess()` e `$batch->reportJobFailure($exception)`, atualizando `pendingJobs`, `failedJobs` e `progress()` em `BatchState`. Quando `allowFailures(false)` (padrão), a primeira falha marca o lote como cancelado automaticamente.

Veja também [Filas e agendamentos](/guide/queues-scheduling) e [Injeção de dependências](/guide/container).
