<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Events;

use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/** Disparado quando uma resposta HTTP é recebida do transporte. */
final readonly class HttpResponseReceived
{
    public function __construct(
        public RequestInterface $request,
        public ResponseInterface $response,
        public float $durationMs,
        public int $attempt = 1,
    ) {
    }
}
