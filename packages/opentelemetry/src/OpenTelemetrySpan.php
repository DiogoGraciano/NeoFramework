<?php

declare(strict_types=1);

namespace NeoFramework\OpenTelemetry;

use NeoFramework\Core\Observability\SpanInterface;
use OpenTelemetry\API\Trace\SpanInterface as OtelSpan;
use OpenTelemetry\API\Trace\StatusCode;
use OpenTelemetry\Context\ScopeInterface;
use Throwable;

/** Um span do OTel por trás do contrato do Core. */
final class OpenTelemetrySpan implements SpanInterface
{
    private bool $ended = false;

    public function __construct(
        private readonly OtelSpan $span,
        private readonly ?ScopeInterface $scope = null,
    ) {
    }

    public function setAttribute(string $key, string|int|float|bool $value): static
    {
        $this->span->setAttribute($key, $value);

        return $this;
    }

    public function recordException(Throwable $exception): static
    {
        $this->span->recordException($exception);
        // Registrar a exceção não marca o span como falho no OTel — sem o
        // status, um trace com erro aparece verde no backend.
        $this->span->setStatus(StatusCode::STATUS_ERROR, $exception->getMessage());

        return $this;
    }

    public function end(): void
    {
        if ($this->ended) {
            return;
        }
        $this->ended = true;

        try {
            $this->span->end();
        } finally {
            $this->scope?->detach();
        }
    }
}
