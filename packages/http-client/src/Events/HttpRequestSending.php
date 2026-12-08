<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Events;

use Psr\Http\Message\RequestInterface;

/** Disparado antes de cada tentativa de envio de requisição HTTP. */
final readonly class HttpRequestSending
{
    /**
     * @param array<string,list<string>|string> $redactedHeaders
     */
    public function __construct(
        public RequestInterface $request,
        public array $redactedHeaders,
        public int $attempt = 1,
    ) {
    }
}
