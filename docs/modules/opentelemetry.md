# OpenTelemetry

O módulo `NeoFramework\OpenTelemetry` adapta os contratos de observabilidade do Core (`TracerInterface` e `MetricsExporterInterface`) para a API oficial do OpenTelemetry.

## Instalação

```bash
composer require neoframework/opentelemetry
```

O pacote instala automaticamente `open-telemetry/api` junto com o adapter. Instale também o SDK e os exportadores (OTLP, Prometheus, etc.) conforme o backend de telemetria escolhido pela sua aplicação.

## Configuração no container

Registre os adapters em `Config/container.php`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Observability\{MetricsExporterInterface, TracerInterface};
use NeoFramework\OpenTelemetry\{OpenTelemetryMetricsExporter, OpenTelemetryTracer};

// $otelTracer (\OpenTelemetry\API\Trace\TracerInterface)
// $otelMeter  (\OpenTelemetry\API\Metrics\MeterInterface)

return [
    TracerInterface::class          => new OpenTelemetryTracer($otelTracer),
    MetricsExporterInterface::class => new OpenTelemetryMetricsExporter($otelMeter),
];
```

## O que o módulo faz

- **`OpenTelemetryTracer`:** inicia spans (`OpenTelemetrySpan`), anexa atributos, registra exceções (`recordException()`) e encerra o span.
- **`OpenTelemetryMetricsExporter`:** traduz `counter()`, `gauge()` e `histogram()` para instrumentos OpenTelemetry reutilizados em cache por nome e tipo.

A configuração de providers, amostragem (sampling), propagadores de contexto e exportadores pertence inteiramente à aplicação e ao SDK OpenTelemetry.

Veja também [Observabilidade](/operations/observability) para conectar `HttpMetricsListener`, `QueueMetricsListener`, `CacheMetricsListener` e `QueryMetricsListener`.
