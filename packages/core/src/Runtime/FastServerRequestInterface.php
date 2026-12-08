<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use Psr\Http\Message\ServerRequestInterface;

/**
 * Contrato interno para adapters PSR-7 lazy de runtimes persistentes.
 *
 * Permite ao kernel e ao roteador lerem host/path sem materializar `SimpleUri`
 * e anexarem atributos iniciais de escopo/rota antes da requisição escapar para
 * middlewares ou controllers, preservando 100% da imutabilidade PSR-7 externa.
 *
 * @internal
 */
interface FastServerRequestInterface extends ServerRequestInterface
{
    public function rawHost(): string;

    public function rawPath(): string;

    public function hasCustomAttributes(): bool;

    public function attachInitialAttribute(string $name, mixed $value, bool $keepUnshared = false): self;

    /**
     * @param array<string,string> $variables
     */
    public function attachRouteAttributes(string $routeKey, mixed $route, string $varsKey, array $variables): self;

    /**
     * @param array<string,string> $variables
     */
    public function attachKernelAndRoute(
        string $scopeKey,
        mixed $scope,
        string $routeKey,
        mixed $route,
        string $varsKey,
        array $variables,
    ): self;

    public function attachLazyKernelAndRoute(\NeoFramework\Core\Routing\RouteDefinition $route): self;
}
