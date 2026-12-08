<?php

declare(strict_types=1);

namespace NeoFramework\Core\Http;

use Closure;
use DI\Container as DIContainer;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Request;
use NeoFramework\Core\Routing\RouteDefinition;

/**
 * Plano pré-compilado para uma rota estática elegível (sem middleware de rota,
 * sem rate-limit, sem CSRF pendente, sem auth/param resolution e sem `DI\factory`).
 *
 * @internal
 */
final readonly class CompiledStaticRoute
{
    /**
     * @param Closure(): mixed $invoker
     */
    public function __construct(
        public RouteDefinition $route,
        public Controller $controller,
        public Closure $invoker,
        public DIContainer $diContainer,
        public int $containerGeneration,
        public Request $emptyRequest,
    ) {
    }
}
