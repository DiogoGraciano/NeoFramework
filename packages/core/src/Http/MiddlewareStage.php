<?php

declare(strict_types=1);

namespace NeoFramework\Core\Http;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Nó imutável de uma cadeia PSR-15 pré-compilada no boot.
 *
 * Evita instanciar um novo `Pipeline` por middleware em cada requisição.
 */
final readonly class MiddlewareStage implements RequestHandlerInterface
{
    public function __construct(
        private MiddlewareInterface $middleware,
        private RequestHandlerInterface $next,
    ) {
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        return $this->middleware->process($request, $this->next);
    }
}
