<?php
declare(strict_types=1);

namespace NeoFramework\Features\Middleware;

use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\RouteDefinition;
use NeoFramework\Features\Attributes\Feature;
use NeoFramework\Features\FeatureManager;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;
use ReflectionClass;
use ReflectionMethod;

/**
 * PSR-15 middleware that enforces `#[Feature]` gates declared on matched routes.
 */
final class FeatureGateMiddleware implements MiddlewareInterface
{
    /** @var array<string,list<Feature>> */
    private array $attributeCache = [];

    public function __construct(
        private readonly FeatureManager $features,
    ) {}

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $route = $request->getAttribute(RequestAttributes::ROUTE);
        if (!$route instanceof RouteDefinition) {
            return $handler->handle($request);
        }

        $attributes = $this->collectFeatures($route->controller, $route->action);
        if ($attributes === []) {
            return $handler->handle($request);
        }

        $identity = AuthContext::current()->identity;
        if ($identity === null) {
            $seeded = $request->getAttribute(RequestAttributes::AUTH_IDENTITY);
            if ($seeded instanceof IdentityInterface) {
                $identity = $seeded;
            }
        }

        foreach ($attributes as $attribute) {
            if (!$this->features->active($attribute->name, $identity)) {
                return Response::fromJson([
                    'type' => 'about:blank',
                    'title' => $attribute->message,
                    'status' => $attribute->statusWhenDisabled,
                    'instance' => $request->getUri()->getPath(),
                ], $attribute->statusWhenDisabled)->withHeader('Content-Type', 'application/problem+json');
            }
        }

        return $handler->handle($request);
    }

    /** @return list<Feature> */
    private function collectFeatures(string $controller, string $action): array
    {
        $cacheKey = $controller . '::' . $action;
        if (isset($this->attributeCache[$cacheKey])) {
            return $this->attributeCache[$cacheKey];
        }

        if (!class_exists($controller)) {
            return $this->attributeCache[$cacheKey] = [];
        }

        $features = [];
        $classReflection = new ReflectionClass($controller);
        foreach ($classReflection->getAttributes(Feature::class) as $attribute) {
            $features[] = $attribute->newInstance();
        }

        if (method_exists($controller, $action)) {
            $methodReflection = new ReflectionMethod($controller, $action);
            foreach ($methodReflection->getAttributes(Feature::class) as $attribute) {
                $features[] = $attribute->newInstance();
            }
        }

        return $this->attributeCache[$cacheKey] = $features;
    }
}
