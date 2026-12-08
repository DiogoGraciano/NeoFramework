# Eventos (PSR-14)

O NeoFramework oferece um dispatcher PSR-14 síncrono. Quando nenhum listener está registrado, despachar um evento custa uma chamada vazia — instrumentação desligada não altera comportamento nem desempenho.

## Registrando listeners

Declare os listeners em `Config/events.php` usando class-strings:

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Events\{ExceptionRaised, JobFailed, ResponseCreated};

return [
    ResponseCreated::class => [
        App\Listeners\RecordLatency::class,
        [App\Listeners\WarnOnSlowRequest::class, 10], // prioridade: maior executa antes
    ],
    JobFailed::class => [
        App\Listeners\AlertOnJobFailure::class,
    ],
];
```

Um listener inexistente falha no registro, não no meio de uma requisição. Inspecione o mapa efetivo com `php neof event:list`.

## Catálogo de eventos

### HTTP, cache e banco

| Evento | Quando ocorre | Payload principal |
|---|---|---|
| `RequestReceived` | início do ciclo HTTP | `request`, `requestId` |
| `RouteMatched` | rota resolvida | `request`, `route`, variáveis |
| `ControllerInvoking` | antes da action (após guard e binding) | `request`, `route` |
| `ControllerInvoked` | após retorno da action | `request`, `route`, `durationMs` |
| `ResponseCreated` | fim do ciclo HTTP | `request`, `response`, `durationMs` |
| `CacheAccessed` | leitura via `Cache::getItem()` | `hit` |
| `QueryExecuted` | consulta via `InstrumentedPdo` | `sql` preparado, `durationMs`, `connection` |
| `ExceptionRaised` | exceção capturada pelo `ErrorHandler` | `request`, `exception`, `status` |

### Filas

| Evento | Quando ocorre | Payload principal |
|---|---|---|
| `JobProcessing` | lock adquirido, antes de executar `handle()` | `job`, `queue` |
| `JobProcessed` | concluiu sem lançar exceção | `job`, `queue`, `durationMs` |
| `JobFailed` | lançou exceção | `job`, `queue`, `exception`, `willRetry`, `durationMs` |

`willRetry` distingue falhas transitórias (que ainda serão reexecutadas) de falhas definitivas, evitando ruído em alertas.

### Migrações e autenticação

| Evento | Quando ocorre | Payload principal |
|---|---|---|
| `MigrationApplied` | por migração aplicada em `migration:up` | `tag`, nº de statements, `dryRun`, `resumed` |
| `MigrationReverted` | por migração revertida em `migration:down` | `tag`, nº de statements, `dryRun`, `source` |
| `UserAuthenticated` | guard estabeleceu identidade | `identity`, `guard` |
| `UserLoggedOut` | sessão ou token invalidado | `identity` (ou `null`), `guard` |
| `LoginFailed` | credencial inválida no `LoginThrottle` | identificador tentado, IP |
| `LoginThrottled` | tentativa recusada por excesso de falhas | identificador, IP, `dimension` (`identifier`\|`ip`), `retryAfter` |

Eventos de autenticação nunca carregam senhas nem tokens crus — apenas a identidade/identificador e metadados de auditoria.

## Compilação em produção

```bash
php neof event:cache
php neof event:clear
php neof event:list
```

`event:cache` valida, ordena por prioridade e grava o mapa em `Cache/events.php`. Listeners declarados como closure reprovam a compilação — utilize sempre class-strings.

## Escopo fora do ciclo HTTP

`Events::dispatch()` resolve o dispatcher a partir do escopo ativo:

- **HTTP:** `HttpKernel` abre um `RequestScope` por requisição.
- **CLI:** `bin/neof` abre um escopo para o processo.
- **Filas:** `JobProcessor` abre um `JobScope` **por job**, isolando eventos, identidade e contexto de log (`jobId`, `job`, `queue`) em workers persistentes.

## Listeners de métricas prontos

`HttpMetricsListener`, `QueueMetricsListener`, `CacheMetricsListener` e `QueryMetricsListener` transformam esses eventos em métricas. Veja [Observabilidade](/operations/observability).
