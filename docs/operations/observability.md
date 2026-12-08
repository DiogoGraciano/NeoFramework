# Observabilidade

Request ID, logs estruturados com redação automática e eventos PSR-14 funcionam out-of-the-box (veja [Logs](/guide/services#logging-estruturado) e [Eventos](/operations/events)). Esta página cobre métricas, tracing distribuído, instrumentação de banco e Debug Toolbar.

## Opt-in por contrato

Os bindings padrão no container são `NullMetricsExporter` e `NullTracer`, com custo desprezível quando a observabilidade está desligada. Para ativar, registre implementações reais em `Config/container.php`:

```php
use NeoFramework\Core\Observability\{MetricsExporterInterface, TracerInterface};
use NeoFramework\OpenTelemetry\{OpenTelemetryMetricsExporter, OpenTelemetryTracer};

return [
    MetricsExporterInterface::class => new OpenTelemetryMetricsExporter($otelMeter),
    TracerInterface::class          => new OpenTelemetryTracer($otelTracer),
];
```

Consulte [Módulo OpenTelemetry](/modules/opentelemetry) para a integração completa com o SDK OpenTelemetry.

## Métricas

```php
interface MetricsExporterInterface
{
    public function counter(string $name, int $value = 1, array $labels = []): void;
    public function gauge(string $name, float $value, array $labels = []): void;
    public function histogram(string $name, float $value, array $labels = []): void;
}
```

### Controle de cardinalidade

Cada combinação de labels cria uma série temporal no backend:

| Adequado como label | Evite sempre |
|---|---|
| método HTTP, status, padrão/nome da rota | path com IDs (`/orders/8123`) |
| nome do job, fila, operação SQL (`select`, `insert`) | id de usuário, e-mail, token |
| classe da exceção | mensagem da exceção ou SQL completo |

### Métricas HTTP prontas

Registre `HttpMetricsListener` em `Config/events.php`:

```php
use NeoFramework\Core\Events\{ExceptionRaised, ResponseCreated};
use NeoFramework\Core\Observability\HttpMetricsListener;

return [
    ResponseCreated::class => [HttpMetricsListener::class],
    ExceptionRaised::class => [HttpMetricsListener::class],
];
```

Métricas emitidas (sempre usando o **padrão** ou nome da rota, nunca o path bruto):

| Métrica | Tipo | Labels |
|---|---|---|
| `http.server.requests` | counter | `method`, `route`, `status` |
| `http.server.duration_ms` | histogram | `method`, `route`, `status` |
| `http.server.exceptions` | counter | `route`, `status`, `type` |

De forma análoga, `QueueMetricsListener`, `CacheMetricsListener` e `QueryMetricsListener` instrumentam filas, cache e consultas SQL.

## Tracing

```php
$span = $tracer->startSpan('pedido.confirmar', ['pedido.id' => $id]);

try {
    // lógica da operação
} catch (\Throwable $e) {
    $span->recordException($e);
    throw $e;
} finally {
    $span->end();
}
```

## Métricas de banco (`InstrumentedPdo`)

A instrumentação de queries é opt-in: envolva a conexão PDO em `Config/container.php`:

```php
use NeoFramework\Core\Observability\InstrumentedPdo;

return [
    \PDO::class => fn (): \PDO => new InstrumentedPdo($dsn, $user, $password, connection: 'principal'),
];
```

`InstrumentedPdo` mede `exec()`, `query()` e cada `execute()` de prepared statements (incluindo queries que falham) e despacha `QueryExecuted`. `QueryMetricsListener` agrupa pela operação (`select`, `insert`, `update`, `delete`, `other`), mantendo baixa cardinalidade e sem vazar dados sensíveis.

## Debug Toolbar (fora de produção)

Quando `app.environment` é diferente de `prod`, cada resposta HTTP recebe o header `X-Debug-Token`, e os perfis ficam acessíveis em `/_debug` e `/_debug/{token}`:

```json
{
  "token": "9f2c1a7b40e35d18",
  "route": "users.index",
  "status": 200,
  "durationMs": 12.4,
  "controllerMs": 8.1,
  "cache": { "hit": 3, "miss": 1 },
  "queries": { "select": { "count": 4, "durationMs": 5.2 } }
}
```

- **Nunca montado em produção:** o `HttpKernel` só registra o middleware fora de `prod`.
- **Apenas agregados:** não armazena corpo de requisição, headers nem valores de SQL.
- **Seguro para workers:** o coletor é instanciado por requisição dentro do `RequestScope`.

## Testando métricas

Use `NeoFramework\Core\Observability\InMemoryMetricsExporter` para inspecionar métricas emitidas em testes unitários e funcionais:

```php
$metrics = new InMemoryMetricsExporter();
// ...
self::assertSame('orders.show', $metrics->samples(HttpMetricsListener::REQUESTS)[0]['labels']['route']);
```
