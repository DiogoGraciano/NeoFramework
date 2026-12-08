<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Exceptions;

use Psr\Http\Client\ClientExceptionInterface;
use RuntimeException;
use Throwable;

/** Lançada quando o circuit breaker está aberto e recusa novas requisições ao serviço. */
final class CircuitOpenException extends RuntimeException implements ClientExceptionInterface
{
    public function __construct(
        public readonly string $service,
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        parent::__construct(
            $message !== '' ? $message : sprintf('Circuit breaker is open for service "%s".', $service),
            $code,
            $previous,
        );
    }
}
