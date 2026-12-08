# NeoFramework OpenTelemetry

Adapter opcional dos contratos de métricas e tracing do NeoFramework Core para
a API do OpenTelemetry.

```bash
composer require neoframework/opentelemetry
```

O pacote instala automaticamente `open-telemetry/api` junto com o adapter. Instale também o SDK e exportadores (OTLP, Prometheus, etc.) conforme o backend escolhido pela sua aplicação.

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

```php
use NeoFramework\OpenTelemetry\{OpenTelemetryMetricsExporter, OpenTelemetryTracer};

$tracer = new OpenTelemetryTracer($otelTracer);
$metrics = new OpenTelemetryMetricsExporter($otelMeter);
```

O pacote adapta a API; a configuração do SDK, propagadores, amostragem e
exportadores continua pertencendo à aplicação.
