<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Tests;

use GuzzleHttp\Client;
use GuzzleHttp\Exception\ConnectException;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\Request as Psr7Request;
use GuzzleHttp\Psr7\Response as Psr7Response;
use InvalidArgumentException;
use LogicException;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Request;
use NeoFramework\Core\Vite;
use NeoFramework\Inertia\Inertia;
use NeoFramework\Inertia\Props\AlwaysProp;
use NeoFramework\Inertia\Props\DeferProp;
use NeoFramework\Inertia\Props\LazyProp;
use NeoFramework\Inertia\Props\MergeProp;
use NeoFramework\Inertia\Ssr\HttpSsrGateway;
use NeoFramework\Inertia\Ssr\SsrGatewayInterface;
use NeoFramework\Inertia\Ssr\SsrResponse;
use NeoFramework\Inertia\Testing\AssertableInertia;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

final class InertiaResponseTest extends TestCase
{
    private ?string $tempDir = null;

    protected function tearDown(): void
    {
        while (($scope = RequestScopeContext::current()) !== null) {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        Vite::reset();
        Config::reset();

        if ($this->tempDir !== null) {
            $this->removeDirectory($this->tempDir);
            $this->tempDir = null;
        }

        parent::tearDown();
    }

    public function testInitialHtmlResponseEscapesDataPageAndIncludesViteAndCustomHead(): void
    {
        $this->tempDir = sys_get_temp_dir() . '/neo_inertia_' . bin2hex(random_bytes(6));
        $publicPath = $this->tempDir . '/public';
        mkdir($publicPath . '/build', 0777, true);

        file_put_contents(
            $publicPath . '/build/manifest.json',
            json_encode([
                'resources/js/app.js' => [
                    'file' => 'assets/app-abc123.js',
                    'isEntry' => true,
                    'css' => ['assets/app-xyz789.css'],
                ],
            ], JSON_THROW_ON_ERROR),
        );

        Config::setRepository(new ConfigRepository(
            sys_get_temp_dir(),
            [
                'app' => ['environment' => 'dev', 'url' => ''],
                'vite' => ['enabled_in_production' => false],
            ],
            false,
        ));

        $vite = new Vite(
            publicPath: $publicPath,
            hotFile: $this->tempDir . '/hot',
            buildPath: 'build',
            urlBase: 'https://cdn.example.test/',
            entrypoints: ['resources/js/app.js'],
        );

        $inertia = new Inertia(
            vite: $vite,
            defaultVersion: 'v1.2.3',
            headRenderer: static fn (array $page): string => '<title>' . htmlspecialchars((string) $page['component'], ENT_QUOTES, 'UTF-8') . '</title>',
        );

        $request = new Request('GET', 'https://app.example.test/users?page=2');
        $response = $inertia->render('Users/Index', [
            'quote' => "O'Reilly & <Friends> \"2026\"",
            'filters' => ['search' => 'ana'],
        ])->toResponse($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertStringContainsString('text/html', $response->getHeaderLine('Content-Type'));
        self::assertSame('X-Inertia', $response->getHeaderLine('Vary'));
        self::assertFalse($response->hasHeader('X-Inertia'));

        $body = (string) $response->getBody();
        self::assertStringContainsString('<title>Users/Index</title>', $body);
        self::assertStringContainsString('https://cdn.example.test/build/assets/app-xyz789.css', $body);
        self::assertStringContainsString('https://cdn.example.test/build/assets/app-abc123.js', $body);
        self::assertStringContainsString('<div id="app" data-page="', $body);
        self::assertStringNotContainsString('<Friends>', $body);

        AssertableInertia::fromResponse($response)
            ->component('Users/Index')
            ->url('/users?page=2')
            ->version('v1.2.3')
            ->where('quote', "O'Reilly & <Friends> \"2026\"")
            ->where('filters.search', 'ana');
    }

    public function testCustomRootViewRendererReceivesPageHeadBodyAndViewData(): void
    {
        $inertia = new Inertia(defaultVersion: '42');
        $inertia->setRootView(static function (array $page, string $head, string $body, array $viewData): string {
            $lang = (string) ($viewData['lang'] ?? 'pt-BR');

            return "<html lang=\"{$lang}\" data-component=\"{$page['component']}\"><head>{$head}</head><body>{$body}</body></html>";
        });

        $response = $inertia->render('Home')
            ->withViewData('lang', 'pt-PT')
            ->withHeadRenderer(static fn (): string => '<meta name="inertia" content="yes">')
            ->toResponse(new Request('GET', '/'));

        $html = (string) $response->getBody();
        self::assertStringStartsWith('<html lang="pt-PT" data-component="Home">', $html);
        self::assertStringContainsString('<meta name="inertia" content="yes">', $html);
        self::assertStringContainsString('<div id="app" data-page="', $html);

        AssertableInertia::fromResponse($response)
            ->component('Home')
            ->url('/')
            ->version('42');
    }

    public function testSsrRendersHeadAndBodyOnSuccessAndFallsBackOnFailure(): void
    {
        $mock = new MockHandler([
            new Psr7Response(
                200,
                ['Content-Type' => 'application/json'],
                json_encode([
                    'head' => ['<title>SSR Dashboard</title>', '<meta name="description" content="Fast">'],
                    'body' => '<div id="app" data-page="{&quot;component&quot;:&quot;Dashboard&quot;}"><h1>Rendered on Server</h1></div>',
                ], JSON_THROW_ON_ERROR),
            ),
            new Psr7Response(500, [], 'Internal Server Error'),
            new Psr7Response(200, [], 'not-json'),
            new ConnectException('Connection refused', new Psr7Request('POST', 'http://127.0.0.1:13714/render')),
        ]);

        $client = new Client(['handler' => HandlerStack::create($mock)]);
        $gateway = new HttpSsrGateway('http://127.0.0.1:13714/render', $client);

        $inertia = new Inertia(ssrGateway: $gateway, defaultVersion: 'ssr-1');
        $request = new Request('GET', '/dashboard');

        // 1. SSR sucesso
        $okResponse = $inertia->render('Dashboard', ['user' => 'Diogo'])->toResponse($request);
        $okHtml = (string) $okResponse->getBody();
        self::assertStringContainsString('<title>SSR Dashboard</title>', $okHtml);
        self::assertStringContainsString('<meta name="description" content="Fast">', $okHtml);
        self::assertStringContainsString('<h1>Rendered on Server</h1>', $okHtml);

        // 2. Fallback em HTTP 500
        $fallback500 = $inertia->render('Dashboard', ['user' => 'Diogo'])->toResponse($request);
        self::assertStringContainsString('<div id="app" data-page="', (string) $fallback500->getBody());
        AssertableInertia::fromResponse($fallback500)
            ->component('Dashboard')
            ->where('user', 'Diogo');

        // 3. Fallback em JSON inválido
        $fallbackJson = $inertia->render('Dashboard', ['user' => 'Ana'])->toResponse($request);
        AssertableInertia::fromResponse($fallbackJson)->where('user', 'Ana');

        // 4. Fallback em erro de transporte
        $fallbackConnect = $inertia->render('Dashboard', ['user' => 'Carlos'])->toResponse($request);
        AssertableInertia::fromResponse($fallbackConnect)->where('user', 'Carlos');
    }

    public function testHttpSsrGatewayThrowsWhenThrowOnErrorIsEnabledAndSupportsStringHead(): void
    {
        $mock = new MockHandler([
            new Psr7Response(200, [], json_encode(['head' => '<title>Single</title>', 'body' => '<div id="app">OK</div>'], JSON_THROW_ON_ERROR)),
            new Psr7Response(502, [], 'Bad Gateway'),
        ]);

        $gateway = new HttpSsrGateway(
            url: 'http://127.0.0.1:13714/render',
            client: new Client(['handler' => HandlerStack::create($mock)]),
            throwOnError: true,
        );

        $ssr = $gateway->dispatch(['component' => 'Home', 'props' => [], 'url' => '/', 'version' => '1']);
        self::assertInstanceOf(SsrResponse::class, $ssr);
        self::assertSame('<title>Single</title>', $ssr->head);
        self::assertSame('<div id="app">OK</div>', $ssr->body);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('HTTP 502');
        $gateway->dispatch(['component' => 'Home', 'props' => [], 'url' => '/', 'version' => '1']);
    }

    public function testHttpSsrGatewayRejectsInvalidConfiguration(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new HttpSsrGateway('');
    }

    public function testJsonResponseForInertiaRequestAndEmptyPropsObjectEncoding(): void
    {
        $inertia = new Inertia(defaultVersion: 'v9');
        $inertia->share('appName', 'Neo');
        $inertia->share('title', 'Shared Title');

        $request = new Request('GET', '/profile?tab=security', ['X-Inertia' => 'true']);
        $response = $inertia->render('Profile/Show', [
            'title' => 'Override Title',
        ])->with('extra', 123)->toResponse($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('true', $response->getHeaderLine('X-Inertia'));
        self::assertSame('X-Inertia', $response->getHeaderLine('Vary'));
        self::assertStringContainsString('application/json', $response->getHeaderLine('Content-Type'));

        AssertableInertia::fromResponse($response)
            ->component('Profile/Show')
            ->url('/profile?tab=security')
            ->version('v9')
            ->where('appName', 'Neo')
            ->where('title', 'Override Title')
            ->where('extra', 123);

        // Empty props serialize as `{}` in JSON payload
        $emptyResponse = (new Inertia())->render('Empty')->toResponse(new Request('GET', '', ['X-Inertia' => 'true']));
        self::assertStringContainsString('"props":{}', (string) $emptyResponse->getBody());
        $emptyAssert = AssertableInertia::fromResponse($emptyResponse)
            ->component('Empty')
            ->url('/');
        self::assertSame([], $emptyAssert->props());
    }

    public function testFullAndPartialReloadPropResolutionWithDotNotation(): void
    {
        $inertia = new Inertia(defaultVersion: 'v1');
        $evaluations = [
            'users' => 0,
            'lazy' => 0,
            'defer' => 0,
            'deferSidebar' => 0,
            'auth' => 0,
            'authSecret' => 0,
            'always' => 0,
            'merge' => 0,
            'ignored' => 0,
        ];

        $buildProps = static function (bool $throwOnIgnored = false) use ($inertia, &$evaluations): array {
            return [
                'users' => static function () use (&$evaluations): array {
                    $evaluations['users']++;

                    return [['id' => 1, 'name' => 'Ana']];
                },
                'stats' => $inertia->lazy(static function () use (&$evaluations): array {
                    $evaluations['lazy']++;

                    return ['total' => 99];
                }),
                'chart' => $inertia->defer(static function () use (&$evaluations): array {
                    $evaluations['defer']++;

                    return [10, 20, 30];
                }, 'analytics'),
                'notifications' => new DeferProp(static function () use (&$evaluations): array {
                    $evaluations['deferSidebar']++;

                    return ['unread' => 3];
                }),
                'feed' => $inertia->merge(static function () use (&$evaluations): array {
                    $evaluations['merge']++;

                    return [['id' => 5]];
                }),
                'auth' => static function () use ($inertia, &$evaluations): array {
                    $evaluations['auth']++;

                    return [
                        'user' => [
                            'name' => 'Diogo',
                            'email' => 'diogo@example.test',
                            'secret' => static function () use (&$evaluations): string {
                                $evaluations['authSecret']++;

                                return 'top-secret';
                            },
                        ],
                        'flash' => $inertia->always(static function () use (&$evaluations): string {
                            $evaluations['always']++;

                            return 'Saved!';
                        }),
                    ];
                },
                'alwaysNested' => [
                    'csrf' => new AlwaysProp('token-abc'),
                    'ignored' => static function () use (&$evaluations, $throwOnIgnored): string {
                        if ($throwOnIgnored) {
                            throw new LogicException('Unrequested closure in sibling branch must not execute.');
                        }
                        $evaluations['ignored']++;

                        return 'full-only';
                    },
                ],
                'action' => 'sort',
            ];
        };

        // 1. Full visit: LazyProp e DeferProp não são avaliados; deferredProps e mergeProps são populados
        $fullResponse = $inertia->render('Dashboard', $buildProps(false))->toResponse(
            new Request('GET', '/dashboard', ['X-Inertia' => 'true']),
        );

        $fullAssert = AssertableInertia::fromResponse($fullResponse)
            ->component('Dashboard')
            ->has('users', 1)
            ->has('feed', 1)
            ->where('auth.user.name', 'Diogo')
            ->where('auth.user.secret', 'top-secret')
            ->where('auth.flash', 'Saved!')
            ->where('alwaysNested.csrf', 'token-abc')
            ->where('alwaysNested.ignored', 'full-only')
            ->where('action', 'sort')
            ->missing('stats')
            ->missing('chart')
            ->missing('notifications')
            ->hasDeferred('chart', 'analytics')
            ->hasDeferred('notifications', 'default')
            ->hasMerge('feed');

        self::assertSame(1, $evaluations['users']);
        self::assertSame(0, $evaluations['lazy']);
        self::assertSame(0, $evaluations['defer']);
        self::assertSame(0, $evaluations['deferSidebar']);
        self::assertSame(1, $evaluations['merge']);
        self::assertSame(1, $evaluations['authSecret']);
        self::assertSame(1, $evaluations['always']);
        self::assertSame(1, $evaluations['ignored']);

        // 2. Partial reload with dot-notation X-Inertia-Partial-Data
        $partialDataResponse = $inertia->render('Dashboard', $buildProps(true))->toResponse(
            new Request('GET', '/dashboard', [
                'X-Inertia' => 'true',
                'X-Inertia-Partial-Component' => 'Dashboard',
                'X-Inertia-Partial-Data' => 'auth.user.name, stats, chart',
            ]),
        );

        $partialAssert = AssertableInertia::fromResponse($partialDataResponse)
            ->missing('users')
            ->missing('feed')
            ->missing('notifications')
            ->missing('auth.user.email')
            ->missing('auth.user.secret')
            ->missing('alwaysNested.ignored')
            ->where('auth.user.name', 'Diogo')
            ->where('auth.flash', 'Saved!')
            ->where('alwaysNested.csrf', 'token-abc')
            ->where('stats.total', 99)
            ->where('chart', [10, 20, 30]);

        self::assertSame([], $partialAssert->deferredProps());
        self::assertSame([], $partialAssert->mergeProps());
        self::assertSame(1, $evaluations['users']); // não reavaliado!
        self::assertSame(1, $evaluations['lazy']);
        self::assertSame(1, $evaluations['defer']);
        self::assertSame(0, $evaluations['deferSidebar']);
        self::assertSame(1, $evaluations['merge']); // não reavaliado!
        self::assertSame(1, $evaluations['authSecret']); // não reavaliado!
        self::assertSame(2, $evaluations['always']);
        self::assertSame(1, $evaluations['ignored']);

        // 3. Partial reload com X-Inertia-Partial-Except apenas (LazyProp/DeferProp continuam omitidos, AlwaysProp permanece)
        $exceptResponse = $inertia->render('Dashboard', $buildProps(true))->toResponse(
            new Request('GET', '/dashboard', [
                'X-Inertia' => 'true',
                'X-Inertia-Partial-Component' => 'Dashboard',
                'X-Inertia-Partial-Except' => 'users,auth.user.secret,alwaysNested',
                'X-Inertia-Reset' => 'feed',
            ]),
        );

        $exceptAssert = AssertableInertia::fromResponse($exceptResponse)
            ->missing('users')
            ->missing('stats')
            ->missing('chart')
            ->missing('auth.user.secret')
            ->missing('alwaysNested.ignored')
            ->where('auth.user.name', 'Diogo')
            ->where('auth.flash', 'Saved!')
            ->where('alwaysNested.csrf', 'token-abc')
            ->has('feed', 1);

        // X-Inertia-Reset suprimiu 'feed' de mergeProps
        self::assertSame([], $exceptAssert->mergeProps());
        self::assertSame(1, $evaluations['users']);
        self::assertSame(1, $evaluations['lazy']);
        self::assertSame(1, $evaluations['defer']);
        self::assertSame(1, $evaluations['authSecret']);

        // 4. X-Inertia-Partial-Component divergente cai em carga completa
        $mismatchResponse = $inertia->render('Dashboard', [
            'normal' => 'ok',
            'lazy' => new LazyProp(static fn (): string => 'never'),
        ])->toResponse(new Request('GET', '/dashboard', [
            'X-Inertia' => 'true',
            'X-Inertia-Partial-Component' => 'OtherComponent',
            'X-Inertia-Partial-Data' => 'lazy',
        ]));

        AssertableInertia::fromResponse($mismatchResponse)
            ->where('normal', 'ok')
            ->missing('lazy');
    }

    public function testPropWrappersSupportNonClosureCallablesAndLiteralValues(): void
    {
        $invokable = new class () {
            public function __invoke(): string
            {
                return 'invoked';
            }
        };

        $lazy = new LazyProp($invokable);
        $defer = new DeferProp($invokable, 'custom');
        $alwaysLiteral = new AlwaysProp('header');
        $alwaysCallable = new AlwaysProp($invokable);
        $mergeLiteral = new MergeProp(['a', 'b']);
        $mergeCallable = new MergeProp($invokable);

        self::assertSame('invoked', $lazy());
        self::assertSame('custom', $defer->group());
        self::assertSame('invoked', $defer());
        self::assertSame('header', $alwaysLiteral());
        self::assertSame('invoked', $alwaysCallable());
        self::assertSame(['a', 'b'], $mergeLiteral());
        self::assertSame('invoked', $mergeCallable());
    }

    /**
     * @return array<string, array{headers: array<string, string>, expectedStatus: int, expectedHeader: string}>
     */
    public static function locationProvider(): array
    {
        return [
            'inertia request returns 409 X-Inertia-Location' => [
                'headers' => ['X-Inertia' => 'true'],
                'expectedStatus' => 409,
                'expectedHeader' => 'X-Inertia-Location',
            ],
            'standard browser request returns 302 Location' => [
                'headers' => [],
                'expectedStatus' => 302,
                'expectedHeader' => 'Location',
            ],
        ];
    }

    /**
     * @param array<string, string> $headers
     */
    #[DataProvider('locationProvider')]
    public function testLocationProducesExpectedStatusAndHeader(
        array $headers,
        int $expectedStatus,
        string $expectedHeader,
    ): void {
        $inertia = new Inertia();
        $request = new Request('GET', '/billing', $headers);

        $response = $inertia->location('https://checkout.example.test/session', $request);

        self::assertSame($expectedStatus, $response->getStatusCode());
        self::assertSame('https://checkout.example.test/session', $response->getHeaderLine($expectedHeader));
    }

    public function testLocationReadsScopedRequestWhenRequestIsOmitted(): void
    {
        $inertia = new Inertia();
        $scope = new RequestScope([
            ServerRequestInterface::class => new Request('GET', '/checkout', ['X-Inertia' => 'true']),
        ]);

        RequestScopeContext::enter($scope);
        try {
            $response = $inertia->location('https://pay.example.test');
            self::assertSame(409, $response->getStatusCode());
            self::assertSame('https://pay.example.test', $response->getHeaderLine('X-Inertia-Location'));
        } finally {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }

        $fallbackResponse = $inertia->location('/login');
        self::assertSame(302, $fallbackResponse->getStatusCode());
        self::assertSame('/login', $fallbackResponse->getHeaderLine('Location'));
    }

    public function testRenderWithMockSsrGatewayAndEmptyComponentValidation(): void
    {
        $gateway = new class () implements SsrGatewayInterface {
            public function dispatch(array $page): ?SsrResponse
            {
                return new SsrResponse('<meta name="ssr" content="1">', '<div id="app">SSR:' . $page['component'] . '</div>');
            }
        };

        $inertia = new Inertia(ssrGateway: $gateway);
        $response = $inertia->render('About')->toResponse(new Request('GET', '/about'));
        $html = (string) $response->getBody();

        self::assertStringContainsString('<meta name="ssr" content="1">', $html);
        self::assertStringContainsString('<div id="app">SSR:About</div>', $html);

        $this->expectException(InvalidArgumentException::class);
        $inertia->render('');
    }

    private function removeDirectory(string $directory): void
    {
        if (!is_dir($directory)) {
            return;
        }

        foreach (scandir($directory) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }

            $path = $directory . '/' . $entry;
            if (is_dir($path)) {
                $this->removeDirectory($path);
            } else {
                @unlink($path);
            }
        }

        @rmdir($directory);
    }
}
