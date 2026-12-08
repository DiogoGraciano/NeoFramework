<?php
declare(strict_types=1);

namespace NeoFramework\Features\Tests;

use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\RouteDefinition;
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Middleware\FeatureGateMiddleware;
use NeoFramework\Features\Testing\FakeFeatures;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class FakeFeaturesTest extends TestCase
{
    public function testFakeFeaturesStateMutationsAndAssertions(): void
    {
        $fake = new FakeFeatures();
        self::assertInstanceOf(FeatureManager::class, $fake);

        $user = new SimpleIdentity('alice');

        $fake->activate('checkout-v2');
        $fake->set('theme', 'dark', $user);
        $fake->set('legacy-banner', false);

        // Assertions must inspect state without counting as application checks.
        $fake->assertActive('checkout-v2');
        $fake->assertActive('theme', $user);
        $fake->assertInactive('legacy-banner');
        $fake->assertInactive('unconfigured');
        $fake->assertNotChecked('checkout-v2');
        $fake->assertNotChecked('theme', $user);
        $fake->assertNotChecked('legacy-banner');

        self::assertTrue($fake->active('checkout-v2'));
        self::assertSame('dark', $fake->value('theme', $user));
        self::assertTrue($fake->inactive('legacy-banner'));

        $fake->assertChecked('checkout-v2');
        $fake->assertChecked('checkout-v2', null);
        $fake->assertChecked('theme');
        $fake->assertChecked('theme', $user);
        $fake->assertChecked('legacy-banner');
        $fake->assertNotChecked('theme', new SimpleIdentity('bob'));

        $fake->deactivate('checkout-v2');
        $fake->assertInactive('checkout-v2');

        $fake->clearChecks();
        $fake->assertNotChecked('checkout-v2');
    }

    public function testAssertionsFailWhenExpectationsAreNotMet(): void
    {
        $fake = new FakeFeatures();
        $fake->activate('alpha');

        $failures = 0;

        try {
            $fake->assertInactive('alpha');
        } catch (AssertionFailedError) {
            $failures++;
        }

        try {
            $fake->assertActive('missing');
        } catch (AssertionFailedError) {
            $failures++;
        }

        try {
            $fake->assertChecked('alpha');
        } catch (AssertionFailedError) {
            $failures++;
        }

        $fake->active('alpha');

        try {
            $fake->assertNotChecked('alpha');
        } catch (AssertionFailedError) {
            $failures++;
        }

        self::assertSame(4, $failures);
    }

    public function testFakeFeaturesIntegratesWithFeatureGateMiddleware(): void
    {
        $fake = new FakeFeatures();
        $fake->activate('gradual-ui');

        $middleware = new FeatureGateMiddleware($fake);
        $route = new RouteDefinition('/rollout-feature', ['GET'], GatedMethodControllerFixture::class, 'rollout');
        $request = (new Request('GET', '/rollout-feature'))->withAttribute(RequestAttributes::ROUTE, $route);

        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return Response::fromJson(['ok' => true]);
            }
        };

        $response = $middleware->process($request, $handler);
        self::assertSame(200, $response->getStatusCode());
        $fake->assertChecked('gradual-ui', null);
    }
}
