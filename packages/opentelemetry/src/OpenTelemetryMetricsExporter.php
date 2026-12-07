<?php

declare(strict_types=1);

namespace NeoFramework\OpenTelemetry;

use NeoFramework\Core\Observability\MetricsExporterInterface;
use OpenTelemetry\API\Metrics\MeterInterface;

/**
 * Adapter do `MetricsExporterInterface` do Core para o OpenTelemetry.
 *
 * Os instrumentos são criados uma vez por nome e reaproveitados: o OTel espera
 * um instrumento por métrica, e recriá-lo a cada chamada produz séries
 * duplicadas no backend além de desperdiçar alocação em todo request.
 */
final class OpenTelemetryMetricsExporter implements MetricsExporterInterface
{
    /** @var array<string,object> */
    private array $instruments = [];

    public function __construct(
        private readonly MeterInterface $meter,
        private readonly int $maxInstruments = 1000,
    ) {
    }

    public function counter(string $name, int $value = 1, array $labels = []): void
    {
        if ($value < 0) {
            throw new \InvalidArgumentException('Counter increment must be non-negative.');
        }

        $instrument = $this->instrument('c:' . $name, fn (): object => $this->meter->createCounter($name));
        $instrument->add($value, $labels);
    }

    public function gauge(string $name, float $value, array $labels = []): void
    {
        // O OTel só tem gauge assíncrono na API estável; um UpDownCounter com o
        // valor absoluto seria errado, porque ele soma. `createGauge` existe a
        // partir da 1.1 e é o instrumento correto para valor instantâneo.
        $instrument = $this->instrument('g:' . $name, fn (): object => $this->meter->createGauge($name));
        $instrument->record($value, $labels);
    }

    public function histogram(string $name, float $value, array $labels = []): void
    {
        $instrument = $this->instrument('h:' . $name, fn (): object => $this->meter->createHistogram($name));
        $instrument->record($value, $labels);
    }

    /**
     * @param callable():object $factory
     */
    private function instrument(string $key, callable $factory): object
    {
        if (isset($this->instruments[$key])) {
            return $this->instruments[$key];
        }

        $instrument = $factory();
        if (count($this->instruments) < $this->maxInstruments) {
            $this->instruments[$key] = $instrument;
        }

        return $instrument;
    }
}
