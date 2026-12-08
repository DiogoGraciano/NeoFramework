# Inspector (Observabilidade)

O módulo `NeoFramework\Inspector` oferece inspeção e observabilidade em runtime para o NeoFramework Core: captura requisições HTTP, queries SQL, acessos a cache, jobs, exceções e eventos de autenticação correlacionados por `batchId`, realiza redação automática de dados sensíveis, calcula métricas agregadas (`p50`/`p95`/`p99`, taxa de erro, *cache hit ratio*, rotas e queries lentas) e expõe um dashboard HTTP protegido (*fail-closed*).

## Instalação

```bash
composer require neoframework/inspector
```

A extensão `ext-pdo` é opcional e necessária apenas ao utilizar `PdoEntryStore`.

## Middleware e Listener (`InspectorMiddleware` e `InspectorListener`)

`InspectorMiddleware` cria ou reutiliza um `batchId` isolado em `NeoFramework\Core\Http\RequestScopeContext::current()` (reaproveitando `neoframework.request_id` quando disponível), anexa o header `X-Inspector-Batch` na resposta (configurável) e limpa o escopo no bloco `finally` — seguro para runtimes persistentes como FrankenPHP, RoadRunner, Swoole e Workerman.

`InspectorListener` é um listener PSR-14 invocável que captura automaticamente eventos do Core (`RequestReceived`, `ResponseCreated`, `QueryExecuted`, `CacheAccessed`, `JobProcessing`, `JobProcessed`, `JobFailed`, `ExceptionRaised`, `UserAuthenticated`, `LoginFailed` e `LoginThrottled`) e permite registrar entradas customizadas (`EntryType::Mail` e `EntryType::HttpClient`) via `recordEvent()`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorListener;
use NeoFramework\Inspector\Middleware\InspectorMiddleware;
use NeoFramework\Inspector\PayloadRedactor;
use NeoFramework\Inspector\Stores\InMemoryEntryStore;

$store = new InMemoryEntryStore(maxEntries: 1000);
$listener = new InspectorListener(
    store: $store,
    slowQueryThresholdMs: 100.0,
    redactor: new PayloadRedactor(),
    enabled: true,
);

$middleware = new InspectorMiddleware(
    attachHeader: true,
    headerName: 'X-Inspector-Batch',
);

// Registro customizado (e-mail ou chamada HTTP externa):
$listener->recordEvent(
    type: EntryType::HttpClient,
    summary: 'POST https://api.pagamentos.example/charges',
    payload: ['headers' => ['Authorization' => 'Bearer segredo']], // redigido para [REDACTED]
    durationMs: 42.5,
    status: '201',
    tags: ['external', 'payments'],
);
```

Use `$listener->disable()`, `$listener->enable()`, `$listener->setEnabled(bool)` e `$listener->isEnabled()` para alternar a coleta dinamicamente.

## Redação automática (`PayloadRedactor`)

`PayloadRedactor` percorre recursivamente arrays aninhados substituindo por `[REDACTED]` chaves sensíveis (`password`, `passwd`, `secret`, `token`, `authorization`, `cookie`, `set-cookie`, `api_key`, `apikey`, `credit_card`, `card_number`, `cvv`, `cpf`, `ssn`), de forma *case-insensitive* e por correspondência exata ou substring. Você pode customizar a lista de chaves e o texto de substituição no construtor de `PayloadRedactor`.

## Stores disponíveis (`EntryStoreInterface`)

- **`PdoEntryStore`:** persiste entradas na tabela `neo_inspector_entries` (PostgreSQL, MySQL/MariaDB e SQLite) com índices em `id`, `batch_id`, `type` e `recorded_at`; crie a tabela via `$store->ensureSchema()`.
- **`FileEntryStore`:** grava linhas JSONL (`inspector-entries.jsonl`) com `flock()` e suporte a `prune()`.
- **`InMemoryEntryStore`:** mantém entradas em memória com teto opcional (`$maxEntries`) para desenvolvimento e testes.

```php
<?php
declare(strict_types=1);

use NeoFramework\Inspector\Stores\FileEntryStore;
use NeoFramework\Inspector\Stores\PdoEntryStore;

$pdoStore = new PdoEntryStore($pdo);
$pdoStore->ensureSchema();

$fileStore = new FileEntryStore(__DIR__ . '/var/inspector/entries.jsonl');

// Remove entradas anteriores ao timestamp informado:
$removed = $pdoStore->prune(time() - 86400);
```

## Métricas agregadas (`MetricsAggregator`)

```php
<?php
declare(strict_types=1);

use NeoFramework\Inspector\MetricsAggregator;

$aggregator = new MetricsAggregator(
    store: $pdoStore,
    sampleLimit: 5000,
    topLimit: 10,
    slowQueryThresholdMs: 100.0,
);

$metrics = $aggregator->aggregate();
// $metrics->totalRequests, $metrics->errorCount, $metrics->errorRatePercent
// $metrics->p50Ms, $metrics->p95Ms, $metrics->p99Ms
// $metrics->slowRoutes, $metrics->slowQueries
// $metrics->cacheHits, $metrics->cacheMisses, $metrics->cacheHitRatioPercent
// $metrics->failedJobs, $metrics->recentExceptions
```

## Dashboard HTML e API JSON (`InspectorDashboardHandler`)

`InspectorDashboardHandler` implementa `Psr\Http\Server\RequestHandlerInterface` e opera em modo **fail-closed por padrão**: se `$gate` for `null` ou retornar `false`, **todas as rotas respondem `403 Forbidden`**.

Rotas `GET` expostas sob `$basePath` (padrão `'/_inspector'`):

- `GET /_inspector`: dashboard HTML *self-contained* com cartões de métricas, rotas lentas, queries lentas, exceções e entradas recentes.
- `GET /_inspector/metrics`: snapshot JSON do `MetricsAggregator` (aceita `?since=<timestamp>`).
- `GET /_inspector/entries`: listagem JSON com filtros `?type=...&limit=...&tag=...` (`type` segue `EntryType`, `limit` limitado entre `1` e `500`).
- `GET /_inspector/entries/{id}`: detalhes JSON de uma entrada específica.
- `GET /_inspector/batches/{batchId}`: timeline JSON correlacionada por `batchId`.

```php
<?php
declare(strict_types=1);

use NeoFramework\Inspector\Http\InspectorDashboardHandler;
use Psr\Http\Message\ServerRequestInterface;

$handler = new InspectorDashboardHandler(
    store: $pdoStore,
    metrics: $aggregator,
    gate: static function (ServerRequestInterface $request): bool {
        return hash_equals(
            $configuredAdminToken,
            $request->getHeaderLine('X-Admin-Token'),
        );
    },
    basePath: '/_inspector',
);
```

> [!WARNING]
> Nunca exponha `InspectorDashboardHandler` sem um callback `$gate` autenticado em produção; o payload e os resumos podem conter metadados operacionais internos da aplicação.

Veja também [Observabilidade](/operations/observability), [Eventos (PSR-14)](/operations/events) e [Runtimes persistentes](/operations/runtimes).
