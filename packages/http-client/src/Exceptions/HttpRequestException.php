<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient\Exceptions;

use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

/** Exceção lançada quando uma requisição HTTP falha no transporte ou em status de erro (`throw()`). */
final class HttpRequestException extends RuntimeException implements ClientExceptionInterface
{
    public function __construct(
        public readonly RequestInterface $request,
        public readonly ?ResponseInterface $response = null,
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        if ($message === '') {
            $message = $response !== null
                ? sprintf('HTTP request "%s %s" failed with status %d.', $request->getMethod(), (string) $request->getUri(), $response->getStatusCode())
                : sprintf('HTTP request "%s %s" failed.', $request->getMethod(), (string) $request->getUri());
        }

        if ($code === 0 && $response !== null) {
            $code = $response->getStatusCode();
        }

        parent::__construct($message, $code, $previous);
    }
}
