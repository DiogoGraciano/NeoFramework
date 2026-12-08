# NeoFramework Inspector

Pacote opcional de inspeção e observabilidade em runtime para o NeoFramework Core: captura de requisições HTTP, queries SQL, leituras de cache, jobs, exceções e eventos de autenticação com correlação por `batchId` via `RequestScopeContext`, redação automática de payload, agregação de métricas (`p50`/`p95`/`p99`, taxa de erro, cache hit ratio, rotas/queries lentas) e dashboard HTTP protegido (fail-closed).

```bash
composer require neoframework/inspector
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Listener e Middleware com correlação por requisição (`RequestScopeContext`)

`InspectorMiddleware` inicializa um `batchId` único em `NeoFramework\Core\Http\RequestScopeContext::current()` (chave `'neoframework.inspector.batch_id'`), anexa o header `X-Inspector-Batch` na resposta e limpa o escopo no bloco `finally` — seguro para runtimes persistentes como FrankenPHP, RoadRunner, Swoole e Workerman.

`InspectorListener` é um listener PSR-14 invocável que captura automaticamente os eventos do Core (`RequestReceived`, `ResponseCreated`, `QueryExecuted`, `CacheAccessed`, `JobProcessing`, `JobProcessed`, `JobFailed`, `ExceptionRaised`, `UserAuthenticated`, `LoginFailed` e `LoginThrottled`), além de permitir registros customizados (`EntryType::Mail`, `EntryType::HttpClient`) via `recordEvent()`:

```php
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
);

$middleware = new InspectorMiddleware(attachHeader: true);

// Registro customizado (e-mail ou chamada HTTP externa)
$listener->recordEvent(
    type: EntryType::HttpClient,
    summary: 'POST https://api.pagamentos.example/charges',
    payload: ['headers' => ['Authorization' => 'Bearer segredo']], // redigido para [REDACTED]
    durationMs: 42.5,
    status: '201',
    tags: ['external', 'payments'],
);
```

## Redação de dados sensíveis (`PayloadRedactor`)

`PayloadRedactor` percorre recursivamente arrays aninhados substituindo por `[REDACTED]` chaves sensíveis (`password`, `passwd`, `secret`, `token`, `authorization`, `cookie`, `set-cookie`, `api_key`, `apikey`, `credit_card`, `card_number`, `cvv`, `cpf`, `ssn`), de forma case-insensitive e por correspondência exata ou substring.

## Stores disponíveis (`PdoEntryStore`, `FileEntryStore`, `InMemoryEntryStore`)

- `PdoEntryStore`: persistência relacional em PostgreSQL, MySQL/MariaDB ou SQLite na tabela `neo_inspector_entries` (com índices em `batch_id`, `type` e `recorded_at`), criada via `$store->ensureSchema()`.
- `FileEntryStore`: gravação incremental em arquivo JSON Lines (JSONL) com `flock()` e suporte a `prune()`.
- `InMemoryEntryStore`: armazenamento em memória com limite opcional de entradas (`$maxEntries`) para desenvolvimento e testes.

```php
use NeoFramework\Inspector\Stores\FileEntryStore;
use NeoFramework\Inspector\Stores\PdoEntryStore;

$pdoStore = new PdoEntryStore($pdo);
$pdoStore->ensureSchema();

$fileStore = new FileEntryStore(__DIR__ . '/var/inspector/entries.jsonl');

// Remove entradas anteriores ao timestamp informado
$removed = $pdoStore->prune(time() - 86400);
```

## Métricas agregadas (`MetricsAggregator`)

```php
use NeoFramework\Inspector\MetricsAggregator;

$aggregator = new MetricsAggregator(
    store: $pdoStore,
    sampleLimit: 5000,
    topLimit: 10,
    slowQueryThresholdMs: 100.0,
);

$metrics = $aggregator->aggregate();
// $metrics->totalRequests, $metrics->errorRatePercent, $metrics->p50Ms, $metrics->p95Ms, $metrics->p99Ms
// $metrics->slowRoutes, $metrics->slowQueries, $metrics->cacheHitRatioPercent, $metrics->failedJobs
```

## Dashboard e API JSON com gate obrigatório (`InspectorDashboardHandler`)

`InspectorDashboardHandler` implementa `Psr\Http\Server\RequestHandlerInterface` e é **fail-closed por padrão**: se nenhum callback `$gate` for informado (`$gate === null`) ou se o callback retornar `false`, **todas as rotas respondem `403 Forbidden`**.

Rotas expostas sob `$basePath` (padrão `/_inspector`):

- `GET /_inspector`: dashboard HTML self-contained com resumo de métricas e tabela de entradas recentes (todas as strings escapadas contra XSS).
- `GET /_inspector/metrics`: snapshot JSON do `MetricsAggregator`.
- `GET /_inspector/entries`: listagem JSON com filtros `?type=...&limit=...&tag=...`.
- `GET /_inspector/entries/{id}`: detalhes JSON de uma entrada específica.
- `GET /_inspector/batches/{batchId}`: timeline JSON correlacionada por `batchId`.

```php
use NeoFramework\Inspector\Http\InspectorDashboardHandler;
use Psr\Http\Message\ServerRequestInterface;

$handler = new InspectorDashboardHandler(
    store: $pdoStore,
    metrics: $aggregator,
    gate: static function (ServerRequestInterface $request): bool {
        // Exemplo: exija autenticação/perfil administrativo em produção
        return $request->getHeaderLine('X-Admin-Token') === $configuredAdminToken;
    },
    basePath: '/_inspector',
);
```
