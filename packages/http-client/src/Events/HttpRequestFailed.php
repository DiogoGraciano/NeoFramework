<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Events;

use Psr\Http\Message\RequestInterface;
use Throwable;

/** Disparado quando o transporte lança uma exceção durante a tentativa de requisição. */
final readonly class HttpRequestFailed
{
    public function __construct(
        public RequestInterface $request,
        public Throwable $exception,
        public float $durationMs,
        public int $attempt = 1,
    ) {
    }
}
