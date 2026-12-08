<?php
declare(strict_types=1);

namespace NeoFramework\Core\Http;

use Psr\Container\ContainerInterface;
use Psr\Http\Server\MiddlewareInterface;

final class MiddlewareResolver
{
    /** @var array<string,MiddlewareInterface> */
    private array $cache = [];

    public function __construct(private readonly ContainerInterface $container) {}

    public function resolve(string|MiddlewareInterface $middleware): MiddlewareInterface
    {
        if ($middleware instanceof MiddlewareInterface) {
            return $middleware;
        }
        if (isset($this->cache[$middleware])) {
            return $this->cache[$middleware];
        }
        $resolved = $this->container->get($middleware);
        if (!$resolved instanceof MiddlewareInterface) throw new \LogicException('Middleware deve implementar PSR-15 MiddlewareInterface.');
        return $this->cache[$middleware] = $resolved;
    }
}
