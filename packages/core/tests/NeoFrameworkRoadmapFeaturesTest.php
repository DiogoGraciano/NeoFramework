<?php
declare(strict_types=1);

namespace Tests;

use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Abstract\Layout;
use NeoFramework\Core\Attributes\Authenticated;
use NeoFramework\Core\Attributes\Authorize;
use NeoFramework\Core\Attributes\Email;
use NeoFramework\Core\Attributes\FromHeader;
use NeoFramework\Core\Attributes\FromQuery;
use NeoFramework\Core\Attributes\FromRoute;
use NeoFramework\Core\Attributes\Length;
use NeoFramework\Core\Attributes\ListOf;
use NeoFramework\Core\Attributes\OpenApiExclude;
use NeoFramework\Core\Attributes\OpenApiOperation;
use NeoFramework\Core\Attributes\OpenApiResponse;
use NeoFramework\Core\Attributes\OpenApiTag;
use NeoFramework\Core\Attributes\RateLimit;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Attributes\Rule;
use NeoFramework\Core\Attributes\Sensitive;
use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Auth\BearerTokenGuard;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\InMemoryTokenRepository;
use NeoFramework\Core\Auth\JwtException;
use NeoFramework\Core\Auth\JwtGuard;
use NeoFramework\Core\Auth\JwtService;
use NeoFramework\Core\Auth\PdoTokenRepository;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Auth\UserProviderInterface;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\AuthConfig;
use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\Config\ConfigurationException;
use NeoFramework\Core\Config\TemplateConfig;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\OpenApi\OpenApiDocument;
use NeoFramework\Core\OpenApi\OpenApiGenerator;
use NeoFramework\Core\OpenApi\OpenApiInfo;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\AttributeLoader;
use NeoFramework\Core\Template;
use NeoFramework\Core\Template\RawHtml;
use NeoFramework\Core\Testing\FakeClock;
use PHPUnit\Framework\TestCase;

enum RoadmapOrderStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
}

final readonly class RoadmapCreateOrderDto
{
    /** @param list<string> $tags */
    public function __construct(
        #[Email]
        public string $customerEmail,
        #[Sensitive]
        #[Length(min: 8, max: 64)]
        public string $secretPin,
        #[Rule('between', [1, 100])]
        public int $quantity,
        public RoadmapOrderStatus $status = RoadmapOrderStatus::Pending,
        #[ListOf('string')]
        public array $tags = [],
        #[FromQuery('dry_run')]
        public bool $dryRun = false,
        #[FromHeader('X-Idempotency-Key')]
        public ?string $idempotencyKey = null,
    ) {
    }
}

final readonly class RoadmapOrderResponseDto
{
    public function __construct(
        public int $id,
        public string $customerEmail,
        public RoadmapOrderStatus $status,
    ) {
    }
}

final readonly class RoadmapShowOrderDto
{
    public function __construct(
        #[FromRoute('id')]
        public int $id,
    ) {
    }
}

#[OpenApiTag('Orders', 'Order management endpoints')]
final class RoadmapOrdersController extends Controller
{
    #[Route('/api/orders', ['POST'], name: 'orders.create')]
    #[Authenticated('jwt', ['orders:write'])]
    #[Authorize('orders.create')]
    #[RateLimit(limit: 30, window: 60)]
    #[OpenApiOperation(summary: 'Create an order', description: 'Creates a new customer order.')]
    #[OpenApiResponse(status: 201, description: 'Created', schema: RoadmapOrderResponseDto::class)]
    public function store(RoadmapCreateOrderDto $input): Response
    {
        return (new Response())->json(['ok' => true], 201);
    }

    #[Route('/api/orders/{id:\d+}', ['GET'], name: 'orders.show')]
    #[Authenticated('bearer')]
    #[OpenApiResponse(status: 200, description: 'Order detail', schema: RoadmapOrderResponseDto::class)]
    public function show(int $id): Response
    {
        return (new Response())->json(['id' => $id]);
    }

    #[Route('/internal/health', ['GET'], name: 'internal.health')]
    #[OpenApiExclude]
    public function hidden(): Response
    {
        return (new Response())->text('ok');
    }
}

final class NeoFrameworkRoadmapFeaturesTest extends TestCase
{
    private string $tmpDir;

    /** @var list<RequestScope> */
    private array $enteredScopes = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->enteredScopes = [];
        $this->tmpDir = sys_get_temp_dir() . '/neo_roadmap_' . bin2hex(random_bytes(6));
        mkdir($this->tmpDir, 0777, true);
    }

    protected function tearDown(): void
    {
        Config::reset();
        while ($this->enteredScopes !== []) {
            RequestScopeContext::leave(array_pop($this->enteredScopes));
        }
        foreach (glob($this->tmpDir . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($this->tmpDir);
        parent::tearDown();
    }

    private function enterFreshScope(): RequestScope
    {
        $scope = new RequestScope();
        RequestScopeContext::enter($scope);
        $this->enteredScopes[] = $scope;

        return $scope;
    }

    // --------------------------------------------------------- Template Auto-Escaping

    public function testTemplateAutoEscapingProtectsVariablesPropertiesAndModifiers(): void
    {
        $file = $this->tmpDir . '/page.html';
        file_put_contents($file, '<p>{NAME}</p><p>{USER->bio}</p><p>{NAME|upper}</p><div>{!RAW_VAR}</div><div>{HTML_VAR}</div><div>{NAME|raw}</div>');

        $tpl = new Template($file, false, '', autoEscape: true);
        $tpl->NAME = '<script>alert("x")</script>';
        $user = new \stdClass();
        $user->bio = '<b>Tom & Jerry</b>';
        $tpl->USER = $user;
        $tpl->RAW_VAR = '<strong>trusted</strong>';
        $tpl->HTML_VAR = RawHtml::of('<em>safe</em>');

        $out = $tpl->parse();

        $this->assertStringContainsString('<p>&lt;script&gt;alert(&quot;x&quot;)&lt;/script&gt;</p>', $out);
        $this->assertStringContainsString('<p>&lt;b&gt;Tom &amp; Jerry&lt;/b&gt;</p>', $out);
        $this->assertStringContainsString('<p>&lt;SCRIPT&gt;ALERT(&quot;X&quot;)&lt;/SCRIPT&gt;</p>', $out);
        $this->assertStringContainsString('<div><strong>trusted</strong></div>', $out);
        $this->assertStringContainsString('<div><em>safe</em></div>', $out);
        $this->assertStringContainsString('<div><script>alert("x")</script></div>', $out);
    }

    public function testTemplateExplicitEscapeModifierDoesNotDoubleEscape(): void
    {
        $file = $this->tmpDir . '/esc.html';
        file_put_contents($file, '{VAL|e}');

        $tplOff = new Template($file, false, '', autoEscape: false);
        $tplOff->VAL = '<b>&</b>';
        $this->assertSame('&lt;b&gt;&amp;&lt;/b&gt;', $tplOff->parse());

        $tplOn = new Template($file, false, '', autoEscape: true);
        $tplOn->VAL = '<b>&</b>';
        $this->assertSame('&lt;b&gt;&amp;&lt;/b&gt;', $tplOn->parse());
    }

    public function testTemplateConfigAndLayoutKeepFrameworkPlaceholdersRawWhenAutoEscapeEnabled(): void
    {
        $repo = new ConfigRepository($this->tmpDir, ['template' => ['cache' => false, 'auto_escape' => true]], false);
        Config::setRepository($repo);

        $cfg = TemplateConfig::from($repo);
        $this->assertFalse($cfg->cache);
        $this->assertTrue($cfg->autoEscape);

        $file = $this->tmpDir . '/form.html';
        file_put_contents($file, '<form>{neof_csrf_token}<p>{MSG}</p></form>');

        $scope = $this->enterFreshScope();
        $scope->set(\NeoFramework\Core\Http\RequestAttributes::SESSION, ['CSRF_TOKEN' => 'tok-123']);

        $layout = new class ($this->tmpDir) extends Layout {
            public function __construct(private string $dir)
            {
            }

            protected function templatePath(string $caminho): string
            {
                return $this->dir . '/' . $caminho;
            }

            public function renderForm(string $msg): string
            {
                $tpl = $this->getTemplate('form.html');
                $tpl->MSG = $msg;

                return $tpl->parse();
            }
        };

        $html = $layout->renderForm('<img src=x onerror=1>');
        $this->assertStringContainsString('<input type="hidden" name="CSRF_TOKEN" value="', $html);
        $this->assertStringContainsString('<p>&lt;img src=x onerror=1&gt;</p>', $html);
    }

    // --------------------------------------------------------- JWT Auth

    public function testJwtServiceRoundTripAndSecurityValidations(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $secret = str_repeat('s', 32);
        $jwt = new JwtService($secret, 'HS256', issuer: 'https://api.example.test', audience: 'mobile', leewaySeconds: 5, clock: $clock);

        $tokenString = $jwt->encode('user-42', ttlSeconds: 120, scopes: ['orders:read', 'orders:write'], claims: ['tenant' => 'acme']);
        $decoded = $jwt->decode($tokenString);

        $this->assertSame('user-42', $decoded->subject());
        $this->assertSame('https://api.example.test', $decoded->issuer());
        $this->assertSame(['mobile'], $decoded->audience());
        $this->assertSame(['orders:read', 'orders:write'], $decoded->scopes());
        $this->assertSame('acme', $decoded->claim('tenant'));
        $this->assertNotNull($decoded->id());

        // Reject tampered payload
        $parts = explode('.', $tokenString);
        $tamperedPayload = rtrim(strtr(base64_encode(json_encode(['sub' => 'admin', 'exp' => 1_700_000_999], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        try {
            $jwt->decode($parts[0] . '.' . $tamperedPayload . '.' . $parts[2]);
            $this->fail('Expected tampered JWT to be rejected.');
        } catch (JwtException) {
            $this->addToAssertionCount(1);
        }

        // Reject alg=none attack
        $noneHeader = rtrim(strtr(base64_encode(json_encode(['typ' => 'JWT', 'alg' => 'none'], JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        try {
            $jwt->decode($noneHeader . '.' . $parts[1] . '.' . $parts[2]);
            $this->fail('Expected alg=none JWT to be rejected.');
        } catch (JwtException) {
            $this->addToAssertionCount(1);
        }

        // Still valid within leeway, rejected once expired past leeway
        $clock->set(1_700_000_124);
        $this->assertSame('user-42', $jwt->decode($tokenString)->subject());

        $clock->set(1_700_000_126);
        $this->expectException(JwtException::class);
        $jwt->decode($tokenString);
    }

    public function testJwtGuardAuthenticatesStatelessProviderAndRevocation(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $jwt = new JwtService(str_repeat('k', 48), 'HS512', clock: $clock);
        $revocations = new InMemoryTokenRepository();
        $provider = new class implements UserProviderInterface {
            public function findById(string $id): ?IdentityInterface
            {
                return $id === 'u-7' ? new SimpleIdentity('u-7') : null;
            }
        };

        $guard = new JwtGuard($jwt, $provider, revokedTokens: $revocations);
        $issued = $guard->issue(new SimpleIdentity('u-7'), ttlSeconds: 300, scopes: ['billing:read']);

        $this->enterFreshScope();

        $request = (new Request('GET', '/api/billing'))->withHeader('Authorization', 'Bearer ' . $issued['token']);
        $identity = $guard->authenticate($request);

        $this->assertNotNull($identity);
        $this->assertSame('u-7', $identity->id());
        $this->assertSame(['billing:read'], AuthContext::current()->scopes);
        $this->assertSame('jwt', AuthContext::current()->guard);

        // Revocation invalidates the JWT immediately
        $guard->revoke($issued['token']);
        $this->assertNull($guard->authenticate($request));

        // AuthConfig validation rejects short JWT secret when enabled
        $this->expectException(ConfigurationException::class);
        AuthConfig::from(new ConfigRepository($this->tmpDir, [
            'auth' => ['jwt' => ['enabled' => true, 'secret' => 'too-short']],
        ], false));
    }

    // --------------------------------------------------------- Persistent PdoTokenRepository

    public function testPdoTokenRepositoryEndToEndWithSqliteAndBearerGuard(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);

        $repo = new PdoTokenRepository($pdo, 'api_tokens');
        $repo->ensureTable();

        $provider = new class implements UserProviderInterface {
            public function findById(string $id): ?IdentityInterface
            {
                return $id === 'user-99' ? new SimpleIdentity('user-99') : null;
            }
        };

        $guard = new BearerTokenGuard($repo, $provider);
        $issued = $guard->issue(new SimpleIdentity('user-99'), new \DateTimeImmutable('+1 hour'), ['orders:read']);

        $this->enterFreshScope();

        $req = (new Request('GET', '/api/orders'))->withHeader('Authorization', 'Bearer ' . $issued['token']);
        $auth = $guard->authenticate($req);
        $this->assertNotNull($auth);
        $this->assertSame('user-99', $auth->id());
        $this->assertSame(['orders:read'], AuthContext::current()->scopes);

        // Refresh rotates token and revokes previous one
        $refreshed = $guard->refresh($issued['token'], new \DateTimeImmutable('+2 hours'));
        $this->assertNotNull($refreshed);
        $this->assertNull($guard->authenticate($req));

        $req2 = (new Request('GET', '/api/orders'))->withHeader('Authorization', 'Bearer ' . $refreshed['token']);
        $this->assertNotNull($guard->authenticate($req2));

        // Revoke all tokens for identity
        $revokedCount = $repo->revokeAllForIdentity('user-99', new \DateTimeImmutable());
        $this->assertSame(1, $revokedCount);
        $this->assertNull($guard->authenticate($req2));

        // Prune expired removes old rows
        $pruned = $repo->pruneExpired(new \DateTimeImmutable('+3 hours'));
        $this->assertSame(2, $pruned);
    }

    // --------------------------------------------------------- OpenAPI 3.1 Generator

    public function testOpenApiGeneratorProducesValid31SpecFromRoutesAndDtoMetadata(): void
    {
        $routes = (new AttributeLoader())->load([RoadmapOrdersController::class]);
        $generator = new OpenApiGenerator();

        $spec = $generator->generate(
            $routes,
            new OpenApiInfo(
                title: 'Orders API',
                version: '2.1.0',
                description: 'Generated from NeoFramework routes',
                servers: [['url' => 'https://api.example.test']],
            ),
        );

        $this->assertSame('3.1.0', $spec['openapi']);
        $this->assertSame('Orders API', $spec['info']['title']);
        $this->assertSame('2.1.0', $spec['info']['version']);

        // Excluded route is omitted
        $this->assertArrayNotHasKey('/internal/health', $spec['paths']);

        // POST /api/orders
        $this->assertArrayHasKey('/api/orders', $spec['paths']);
        $createOp = $spec['paths']['/api/orders']['post'];
        $this->assertSame('orders.create', $createOp['operationId']);
        $this->assertSame('Create an order', $createOp['summary']);
        $this->assertSame(['Orders'], $createOp['tags']);
        $this->assertSame([['jwtAuth' => ['orders:write']]], $createOp['security']);

        // Query + Header parameters extracted from DTO attributes
        $paramNames = array_column($createOp['parameters'], 'name');
        $this->assertContains('dry_run', $paramNames);
        $this->assertContains('X-Idempotency-Key', $paramNames);

        // Request body contains body-only properties with validation constraints and sensitive metadata
        $bodySchema = $createOp['requestBody']['content']['application/json']['schema'];
        $this->assertSame('email', $bodySchema['properties']['customerEmail']['format']);
        $this->assertSame('password', $bodySchema['properties']['secretPin']['format']);
        $this->assertTrue($bodySchema['properties']['secretPin']['writeOnly']);
        $this->assertSame(8, $bodySchema['properties']['secretPin']['minLength']);
        $this->assertSame(64, $bodySchema['properties']['secretPin']['maxLength']);
        $this->assertSame(1, $bodySchema['properties']['quantity']['minimum']);
        $this->assertSame(100, $bodySchema['properties']['quantity']['maximum']);
        $this->assertSame(['$ref' => '#/components/schemas/RoadmapOrderStatus', 'default' => 'pending'], $bodySchema['properties']['status']);
        $this->assertSame('array', $bodySchema['properties']['tags']['type']);
        $this->assertSame(['type' => 'string'], $bodySchema['properties']['tags']['items']);

        // Responses include explicit 201 + inferred 401, 403, 422, 429 with ProblemDetails
        $this->assertArrayHasKey('201', $createOp['responses']);
        $this->assertArrayHasKey('401', $createOp['responses']);
        $this->assertArrayHasKey('403', $createOp['responses']);
        $this->assertArrayHasKey('422', $createOp['responses']);
        $this->assertArrayHasKey('429', $createOp['responses']);
        $this->assertArrayHasKey('ProblemDetails', $spec['components']['schemas']);
        $this->assertArrayHasKey('RoadmapOrderStatus', $spec['components']['schemas']);
        $this->assertSame(['pending', 'paid'], $spec['components']['schemas']['RoadmapOrderStatus']['enum']);
        $this->assertArrayHasKey('jwtAuth', $spec['components']['securitySchemes']);
        $this->assertArrayHasKey('bearerAuth', $spec['components']['securitySchemes']);

        // GET /api/orders/{id}
        $showOp = $spec['paths']['/api/orders/{id}']['get'];
        $this->assertSame('id', $showOp['parameters'][0]['name']);
        $this->assertSame('path', $showOp['parameters'][0]['in']);
        $this->assertSame('integer', $showOp['parameters'][0]['schema']['type']);

        // HTTP document helpers
        $jsonResp = OpenApiDocument::jsonResponse($spec);
        $this->assertSame(200, $jsonResp->getStatusCode());
        $this->assertStringContainsString('application/openapi+json', $jsonResp->getHeaderLine('Content-Type'));
        $this->assertSame('3.1.0', json_decode((string) $jsonResp->getBody(), true, 512, JSON_THROW_ON_ERROR)['openapi']);

        $uiResp = OpenApiDocument::swaggerUiResponse('/openapi.json', 'Orders <Docs>');
        $this->assertSame(200, $uiResp->getStatusCode());
        $this->assertStringContainsString('Orders &lt;Docs&gt;', (string) $uiResp->getBody());
        $this->assertStringContainsString('SwaggerUIBundle', (string) $uiResp->getBody());
    }
}
