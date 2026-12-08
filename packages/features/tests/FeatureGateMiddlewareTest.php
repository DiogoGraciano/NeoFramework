<?php
declare(strict_types=1);

namespace NeoFramework\Features\Tests;

use DI\ContainerBuilder;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Middleware;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\RouteDefinition;
use NeoFramework\Core\Testing\TestClient;
use NeoFramework\Features\Attributes\Feature;
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Middleware\FeatureGateMiddleware;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

#[Middleware(FeatureGateMiddleware::class)]
#[Feature('beta-suite', statusWhenDisabled: 404, message: 'Beta suite unavailable')]
final class GatedClassControllerFixture extends Controller
{
    #[Route('/beta/dashboard', ['GET'])]
    public function dashboard(): Response
    {
        return $this->json(['section' => 'dashboard']);
    }

    #[Route('/beta/reports', ['GET'])]
    #[Feature('advanced-reports', statusWhenDisabled: 403, message: 'Reports disabled for this account')]
    public function reports(): Response
    {
        return $this->json(['section' => 'reports']);
    }
}

#[Middleware(FeatureGateMiddleware::class)]
final class GatedMethodControllerFixture extends Controller
{
    #[Route('/rollout-feature', ['GET'])]
    #[Feature('gradual-ui', statusWhenDisabled: 404, message: 'Rollout inactive')]
    public function rollout(): Response
    {
        return $this->json(['ok' => true]);
    }

    #[Route('/public-endpoint', ['GET'])]
    public function open(): Response
    {
        return $this->json(['open' => true]);
    }
}

final class FeatureGateMiddlewareTest extends TestCase
{
    protected function tearDown(): void
    {
        while (($scope = RequestScopeContext::current()) !== null) {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }
    }

    public function testBlocksWithProblemDetailsWhenFeatureIsInactive(): void
    {
        $features = new FeatureManager();
        $middleware = new FeatureGateMiddleware($features);

        $route = new RouteDefinition('/beta/reports', ['GET'], GatedClassControllerFixture::class, 'reports');
        $request = (new Request('GET', '/beta/reports'))->withAttribute(RequestAttributes::ROUTE, $route);

        $called = false;
        $handler = new class ($called) implements RequestHandlerInterface {
            public function __construct(private bool &$called) {}

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;

                return Response::fromJson(['ok' => true]);
            }
        };

        $response = $middleware->process($request, $handler);

        self::assertFalse($called);
        self::assertSame(404, $response->getStatusCode());
        self::assertSame('application/problem+json', $response->getHeaderLine('Content-Type'));
        $payload = json_decode((string) $response->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'type' => 'about:blank',
            'title' => 'Beta suite unavailable',
            'status' => 404,
            'instance' => '/beta/reports',
        ], $payload);

        $features->activate('beta-suite');
        $response403 = $middleware->process($request, $handler);
        self::assertFalse($called);
        self::assertSame(403, $response403->getStatusCode());
        self::assertSame('application/problem+json', $response403->getHeaderLine('Content-Type'));
        $payload403 = json_decode((string) $response403->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Reports disabled for this account', $payload403['title']);
        self::assertSame(403, $payload403['status']);
    }

    public function testPassesThroughWhenAllFeaturesAreActiveOrNoRoutePresent(): void
    {
        $features = new FeatureManager();
        $features->activate('beta-suite');
        $features->activate('advanced-reports');

        $middleware = new FeatureGateMiddleware($features);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return Response::fromJson(['passed' => true]);
            }
        };

        $noRouteResponse = $middleware->process(new Request('GET', '/health'), $handler);
        self::assertSame(200, $noRouteResponse->getStatusCode());

        $route = new RouteDefinition('/beta/reports', ['GET'], GatedClassControllerFixture::class, 'reports');
        $request = (new Request('GET', '/beta/reports'))->withAttribute(RequestAttributes::ROUTE, $route);
        $allowedResponse = $middleware->process($request, $handler);
        self::assertSame(200, $allowedResponse->getStatusCode());
        self::assertSame('{"passed":true}', (string) $allowedResponse->getBody());
    }

    public function testEvaluatesIdentityScopedRolloutUsingAuthContextAndTestClient(): void
    {
        $features = new FeatureManager();
        $features->defineRollout('gradual-ui', 50);

        $enabledUser = null;
        $disabledUser = null;
        for ($i = 0; $i < 100; $i++) {
            $candidate = new SimpleIdentity('user-' . $i);
            if ($features->active('gradual-ui', $candidate)) {
                $enabledUser ??= $candidate;
            } else {
                $disabledUser ??= $candidate;
            }
            if ($enabledUser !== null && $disabledUser !== null) {
                break;
            }
        }

        self::assertNotNull($enabledUser);
        self::assertNotNull($disabledUser);

        // Direct PSR-15 check with AuthContext inside a RequestScope.
        $middleware = new FeatureGateMiddleware($features);
        $route = new RouteDefinition('/rollout-feature', ['GET'], GatedMethodControllerFixture::class, 'rollout');
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return Response::fromJson(['ok' => true]);
            }
        };

        $scope = new RequestScope();
        RequestScopeContext::enter($scope);
        try {
            AuthContext::set($disabledUser);
            $blocked = $middleware->process((new Request('GET', '/rollout-feature'))->withAttribute(RequestAttributes::ROUTE, $route), $handler);
            self::assertSame(404, $blocked->getStatusCode());

            AuthContext::set($enabledUser);
            $allowed = $middleware->process((new Request('GET', '/rollout-feature'))->withAttribute(RequestAttributes::ROUTE, $route), $handler);
            self::assertSame(200, $allowed->getStatusCode());
        } finally {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        // End-to-end integration with NeoFramework TestClient.
        $container = (new ContainerBuilder())->addDefinitions([
            FeatureManager::class => $features,
        ])->build();

        $client = TestClient::forControllers([GatedMethodControllerFixture::class], container: $container);

        $client->getJson('/public-endpoint')->assertOk()->assertJsonPath('open', true);

        $client->actingAs($disabledUser)
            ->getJson('/rollout-feature')
            ->assertStatus(404)
            ->assertContentType('application/problem+json')
            ->assertJsonPath('title', 'Rollout inactive');

        $client->actingAs($enabledUser)
            ->getJson('/rollout-feature')
            ->assertOk()
            ->assertJsonPath('ok', true);
    }
}
