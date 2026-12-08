<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Tests;

use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Inertia\Inertia;
use NeoFramework\Inertia\Middleware\InertiaMiddleware;
use NeoFramework\Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use RuntimeException;

final class InertiaMiddlewareAndScopeTest extends TestCase
{
    protected function tearDown(): void
    {
        while (($scope = RequestScopeContext::current()) !== null) {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        parent::tearDown();
    }

    /**
     * @return array<string, array{method: string, headers: array<string, string>, serverVersion: string, expectedStatus: int}>
     */
    public static function versionMismatchProvider(): array
    {
        return [
            'inertia GET with stale version returns 409' => [
                'method' => 'GET',
                'headers' => ['X-Inertia' => 'true', 'X-Inertia-Version' => 'v1'],
                'serverVersion' => 'v2',
                'expectedStatus' => 409,
            ],
            'inertia GET with missing version when server sets one returns 409' => [
                'method' => 'GET',
                'headers' => ['X-Inertia' => 'true'],
                'serverVersion' => 'v2',
                'expectedStatus' => 409,
            ],
            'inertia GET with matching version proceeds' => [
                'method' => 'GET',
                'headers' => ['X-Inertia' => 'true', 'X-Inertia-Version' => 'v2'],
                'serverVersion' => 'v2',
                'expectedStatus' => 200,
            ],
            'inertia POST with different version is not rejected with 409' => [
                'method' => 'POST',
                'headers' => ['X-Inertia' => 'true', 'X-Inertia-Version' => 'v1'],
                'serverVersion' => 'v2',
                'expectedStatus' => 200,
            ],
            'non-inertia GET ignores version mismatch' => [
                'method' => 'GET',
                'headers' => ['X-Inertia-Version' => 'v1'],
                'serverVersion' => 'v2',
                'expectedStatus' => 200,
            ],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('versionMismatchProvider')]
    public function testVersionCheckBehavior(
        string $method,
        array $headers,
        string $serverVersion,
        int $expectedStatus,
    ): void {
        $inertia = new Inertia();
        $handlerCalled = false;

        $middleware = new InertiaMiddleware(
            inertia: $inertia,
            sharedCallback: static fn (ServerRequestInterface $req): array => ['method' => $req->getMethod()],
            versionCallback: static fn (): string => $serverVersion,
        );

        $handler = new class ($inertia, $handlerCalled) implements RequestHandlerInterface {
            public function __construct(
                private readonly Inertia $inertia,
                private bool &$called,
            ) {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                $this->called = true;

                return $this->inertia->render('Dashboard')->toResponse($request);
            }
        };

        $request = new Request($method, 'https://example.test/dashboard?filter=active', $headers);
        $response = $middleware->process($request, $handler);

        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertStringContainsString('X-Inertia', $response->getHeaderLine('Vary'));

        if ($expectedStatus === 409) {
            self::assertFalse($handlerCalled);
            self::assertSame('https://example.test/dashboard?filter=active', $response->getHeaderLine('X-Inertia-Location'));
        } else {
            self::assertTrue($handlerCalled);
            AssertableInertia::fromResponse($response)
                ->component('Dashboard')
                ->version($serverVersion)
                ->where('method', $method);
        }
    }

    /**
     * @return array<string, array{method: string, headers: array<string, string>, handlerStatus: int, expectedStatus: int}>
     */
    public static function redirectMethodsProvider(): array
    {
        return [
            'inertia PUT 302 becomes 303' => [
                'method' => 'PUT',
                'headers' => ['X-Inertia' => 'true'],
                'handlerStatus' => 302,
                'expectedStatus' => 303,
            ],
            'inertia PATCH 302 becomes 303' => [
                'method' => 'PATCH',
                'headers' => ['X-Inertia' => 'true'],
                'handlerStatus' => 302,
                'expectedStatus' => 303,
            ],
            'inertia DELETE 302 becomes 303' => [
                'method' => 'DELETE',
                'headers' => ['X-Inertia' => 'true'],
                'handlerStatus' => 302,
                'expectedStatus' => 303,
            ],
            'inertia POST 302 stays 302' => [
                'method' => 'POST',
                'headers' => ['X-Inertia' => 'true'],
                'handlerStatus' => 302,
                'expectedStatus' => 302,
            ],
            'non-inertia PUT 302 stays 302' => [
                'method' => 'PUT',
                'headers' => [],
                'handlerStatus' => 302,
                'expectedStatus' => 302,
            ],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('redirectMethodsProvider')]
    public function testPutPatchDeleteRedirectsConvertToSeeOther(
        string $method,
        array $headers,
        int $handlerStatus,
        int $expectedStatus,
    ): void {
        $inertia = new Inertia();
        $middleware = new InertiaMiddleware($inertia);

        $handler = new class ($handlerStatus) implements RequestHandlerInterface {
            public function __construct(private readonly int $status)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response($this->status))
                    ->withHeader('Location', '/users')
                    ->withHeader('Vary', 'Accept-Encoding');
            }
        };

        $response = $middleware->process(new Request($method, '/users/1', $headers), $handler);

        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertSame('/users', $response->getHeaderLine('Location'));
        self::assertSame('Accept-Encoding, X-Inertia', $response->getHeaderLine('Vary'));
    }

    public function testMiddlewareAppliesAndRestoresStateEvenWhenHandlerThrows(): void
    {
        $inertia = new Inertia(defaultVersion: 'base');
        $inertia->share('app', 'Neo');

        $middleware = new InertiaMiddleware(
            inertia: $inertia,
            sharedCallback: static fn (): array => ['tenant' => 'acme', 'auth.user' => 'Diogo'],
            versionCallback: static fn (): string => 'req-v2',
            rootView: static fn (array $page, string $head, string $body): string => "<custom>{$body}</custom>",
        );

        $throwingHandler = new class () implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                throw new RuntimeException('handler failed');
            }
        };

        try {
            $middleware->process(new Request('GET', '/fail'), $throwingHandler);
            self::fail('Expected RuntimeException to be thrown.');
        } catch (RuntimeException $exception) {
            self::assertSame('handler failed', $exception->getMessage());
        }

        self::assertSame(['app' => 'Neo'], $inertia->getShared());
        self::assertSame('base', $inertia->getVersion());

        $html = (string) $inertia->render('Fallback')->toResponse(new Request('GET', '/'))->getBody();
        self::assertStringNotContainsString('<custom>', $html);
    }

    public function testMiddlewareAppliesCustomRootViewOnHtmlResponse(): void
    {
        $inertia = new Inertia();
        $middleware = new InertiaMiddleware(
            inertia: $inertia,
            rootView: static fn (array $page, string $head, string $body): string => "<main data-v=\"{$page['version']}\">{$body}</main>",
            versionCallback: static fn (): string => 'asset-99',
        );

        $handler = new class ($inertia) implements RequestHandlerInterface {
            public function __construct(private readonly Inertia $inertia)
            {
            }

            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return $this->inertia->render('Welcome', ['ok' => true])->toResponse($request);
            }
        };

        $response = $middleware->process(new Request('GET', '/welcome'), $handler);
        $html = (string) $response->getBody();

        self::assertStringStartsWith('<main data-v="asset-99">', $html);
        self::assertSame('X-Inertia', $response->getHeaderLine('Vary'));
        AssertableInertia::fromResponse($response)
            ->component('Welcome')
            ->version('asset-99')
            ->where('ok', true);
    }

    public function testRequestScopeIsolationAcrossSequentialAndInterleavedRequestsAndReset(): void
    {
        $inertia = new Inertia(defaultVersion: 'default-v');
        self::assertInstanceOf(ResettableInterface::class, $inertia);

        // Boot-time global shared prop
        $inertia->share('appName', 'NeoFramework');

        // Request 1
        $scope1 = new RequestScope();
        RequestScopeContext::enter($scope1);
        try {
            $inertia->share('user', 'Alice');
            $inertia->share('auth.role', 'admin');
            $inertia->version('v-req-1');
            $inertia->setRootView(static fn (array $p, string $h, string $b): string => "<req1>{$b}</req1>");

            self::assertSame('Alice', $inertia->getShared('user'));
            self::assertSame('admin', $inertia->getShared('auth.role'));
            self::assertSame('v-req-1', $inertia->getVersion());

            $res1 = $inertia->render('Home')->toResponse(new Request('GET', '/one'));
            self::assertStringStartsWith('<req1>', (string) $res1->getBody());
        } finally {
            $scope1->reset();
            RequestScopeContext::leave($scope1);
        }

        // Request 2 must NOT see Request 1 state
        $scope2 = new RequestScope();
        RequestScopeContext::enter($scope2);
        try {
            self::assertSame('NeoFramework', $inertia->getShared('appName'));
            self::assertNull($inertia->getShared('user'));
            self::assertNull($inertia->getShared('auth.role'));
            self::assertSame('default-v', $inertia->getVersion());

            $res2 = $inertia->render('About')->toResponse(new Request('GET', '/two'));
            $html2 = (string) $res2->getBody();
            self::assertStringNotContainsString('<req1>', $html2);

            AssertableInertia::fromResponse($res2)
                ->component('About')
                ->version('default-v')
                ->where('appName', 'NeoFramework')
                ->missing('user');

            // flushShared inside scope2 must not wipe boot-time fallback for outside or scope3
            $inertia->flushShared();
            self::assertSame([], $inertia->getShared());
        } finally {
            $scope2->reset();
            RequestScopeContext::leave($scope2);
        }

        // Outside scope still has boot-time appName until reset()
        self::assertSame(['appName' => 'NeoFramework'], $inertia->getShared());

        // Interleaved coroutine-style switching between two scopes
        $scopeA = new RequestScope();
        $scopeB = new RequestScope();

        RequestScopeContext::enter($scopeA);
        $inertia->share('tenant', 'TenantA');
        RequestScopeContext::leave($scopeA);

        RequestScopeContext::enter($scopeB);
        $inertia->share('tenant', 'TenantB');
        self::assertSame('TenantB', $inertia->getShared('tenant'));
        RequestScopeContext::leave($scopeB);

        RequestScopeContext::enter($scopeA);
        self::assertSame('TenantA', $inertia->getShared('tenant'));
        $scopeA->reset();
        RequestScopeContext::leave($scopeA);

        $scopeB->reset();

        // Explicit reset() clears fallback state outside scope
        $inertia->version('temp-version');
        $inertia->setRootView(static fn (array $p, string $h, string $b): string => "<temp>{$b}</temp>");
        $inertia->reset();

        self::assertSame([], $inertia->getShared());
        self::assertSame('default-v', $inertia->getVersion());
        $afterResetHtml = (string) $inertia->render('Clean')->toResponse(new Request('GET', '/clean'))->getBody();
        self::assertStringNotContainsString('<temp>', $afterResetHtml);
    }

    public function testAssertableInertiaSupportsJsonAndHtmlIncludingNullAndSingleQuotedAttributes(): void
    {
        $htmlResponse = Response::fromHtml(
            "<!DOCTYPE html><html><body><div id='app' data-page='"
            . htmlspecialchars(
                json_encode([
                    'component' => 'Posts/List',
                    'props' => [
                        'nullable' => null,
                        'posts' => [['id' => 1], ['id' => 2]],
                        'action' => 'sort',
                    ],
                    'url' => '/posts',
                    'version' => '1',
                ], JSON_THROW_ON_ERROR),
                ENT_QUOTES,
                'UTF-8',
            )
            . "'></div></body></html>",
        );

        $assert = AssertableInertia::fromResponse($htmlResponse)
            ->component('Posts/List')
            ->url('/posts')
            ->version('1')
            ->has('nullable')
            ->has('posts', 2)
            ->count('posts', 2)
            ->where('nullable', null)
            ->where('action', 'sort')
            ->where('posts', static fn (array $posts): bool => count($posts) === 2)
            ->missing('nonexistent.key');

        self::assertNull($assert->prop('nullable'));
        self::assertSame('default', $assert->prop('nonexistent', 'default'));
        self::assertCount(2, $assert->props()['posts']);
    }
}
