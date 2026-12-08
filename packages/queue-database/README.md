# NeoFramework Queue Database

Driver opcional de filas em banco relacional via PDO (PostgreSQL, MySQL/MariaDB e SQLite) com dead-letter queue (DLQ), estratégias de backoff, encadeamento (`JobChain`) e execução em lote (`JobBatch`) para o NeoFramework Core.

```bash
composer require neoframework/queue-database
```

O Composer verifica automaticamente a presença da extensão PHP `ext-pdo`.

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## `DatabaseQueueClient`

`DatabaseQueueClient` implementa `NeoFramework\Core\Jobs\Interfaces\Client` com transações atômicas (`FOR UPDATE SKIP LOCKED` em PostgreSQL/MySQL e `BEGIN IMMEDIATE` em SQLite) e criação portável do schema (`neo_jobs`, `neo_failed_jobs` e `neo_job_locks`):

```php
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\JobProcessor;
use NeoFramework\QueueDatabase\BackoffStrategy;
use NeoFramework\QueueDatabase\DatabaseQueueClient;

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

## Dead-Letter Queue (DLQ)

Jobs que excedem o limite de tentativas são registrados em `neo_failed_jobs` via `markAsFailed()` e podem ser inspecionados, reprocessados ou limpos:

```php
// Listar falhas recentes (todas as filas ou filtrando por fila)
$failed = $client->failedJobs(queue: 'emails', limit: 25);

foreach ($failed as $record) {
    $job = $record->toJobEntity();
    // Reenfileira zerando tentativas e erro, removendo da DLQ
    $client->retryFailed($record->id);
}

// Limpar DLQ de uma fila específica (ou null para todas)
$removed = $client->flushFailed('emails');
```

## Estratégias de Backoff (`BackoffStrategy`)

`BackoffStrategy` suporta atraso `fixed`, `linear` e `exponential` com teto opcional em `maxSeconds`:

```php
use NeoFramework\QueueDatabase\BackoffStrategy;

$fixed = BackoffStrategy::fixed(10);                         // 10s, 10s, 10s
$linear = BackoffStrategy::linear(5, maxSeconds: 30);        // 5s, 10s, 15s, 20s, 25s, 30s
$exp = BackoffStrategy::exponential(5, 2.0, maxSeconds: 60); // 5s, 10s, 20s, 40s, 60s
```

## Encadeamento sequencial (`JobChain`)

`JobChain` permite despachar uma sequência de `JobEntity` para uma fila ou executá-la de forma síncrona interrompendo imediatamente ao primeiro erro:

```php
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\QueueDatabase\JobChain;

$chain = (new JobChain())
    ->add(new JobEntity(ValidateOrderJob::class, [101]))
    ->add(new JobEntity(ChargePaymentJob::class, [101]), 'payments')
    ->add(new JobEntity(SendReceiptJob::class, [101]), 'emails')
    ->catch(static function (Throwable $e, JobEntity $failedStep): void {
        // Tratamento quando uma etapa falha
    });

// Despacho assíncrono no Client configurado
$chain->dispatch($client);

// Ou execução síncrona sequencial (não executa etapas seguintes após falha)
$ok = $chain->runSynchronously();
```

## Lotes de jobs (`JobBatch`)

`JobBatch` coordena múltiplos jobs com estado persistido em `InMemoryBatchStore` ou `PdoBatchStore` (`neo_job_batches`) e callbacks `then`, `catch` e `finally`:

```php
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\QueueDatabase\BatchState;
use NeoFramework\QueueDatabase\JobBatch;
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
        // Executado ao término do lote, independente de falhas
    });

$state = $batch->dispatch();
```
