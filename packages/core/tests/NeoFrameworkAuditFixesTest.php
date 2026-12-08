<?php
declare(strict_types=1);

namespace Tests;

use DI\ContainerBuilder;
use GuzzleHttp\Psr7\Utils;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Authenticated;
use NeoFramework\Core\Attributes\RateLimit;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Auth\BearerTokenGuard;
use NeoFramework\Core\Auth\GuardRegistry;
use NeoFramework\Core\Auth\InMemoryTokenRepository;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\AppConfig;
use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\Config\CorsConfig;
use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Criptrografy;
use NeoFramework\Core\Http\DtoBinder;
use NeoFramework\Core\Middleware\Cors;
use NeoFramework\Core\Middleware\Csrf;
use NeoFramework\Core\RateLimit\FixedWindowRateLimiter;
use NeoFramework\Core\RateLimit\InMemoryRateLimitStore;
use NeoFramework\Core\RateLimit\RateLimiterInterface;
use NeoFramework\Core\RateLimit\RateLimitKey;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\AttributeLoader;
use NeoFramework\Core\Routing\RouteCompiler;
use NeoFramework\Core\Routing\SignedUrlGenerator;
use NeoFramework\Core\Routing\UrlGenerator;
use NeoFramework\Core\Runtime\RuntimeDoctor;
use NeoFramework\Core\Session;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\Core\Testing\TestClient;
use NeoFramework\Image\GdImageProcessor;
use NeoFramework\RoadRunner\SessionBridge;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

enum AuditIntEnumFixture: int
{
    case First = 1;
    case Second = 2;
}

final readonly class AuditServiceFixture
{
    public function __construct(public \PDO|null $unused = null)
    {
    }
}

final readonly class AuditDtoFixture
{
    /** @param array<string,mixed> $meta */
    public function __construct(
        public AuditIntEnumFixture $level,
        public array $meta = [],
    ) {
    }
}

final class AuditControllerFixture extends Controller
{
    #[Route('/audit/posts/{page?:\d+}', ['GET'], false, 'audit.posts')]
    public function posts(?int $page = 1): Response
    {
        return $this->json(['page' => $page]);
    }

    #[Route('/audit/enum/{level}', ['GET'], false, 'audit.enum')]
    public function byEnum(AuditIntEnumFixture $level): Response
    {
        return $this->json(['level' => $level->value]);
    }

    #[Route('/audit/dto', ['POST'], false, 'audit.dto')]
    public function dto(AuditDtoFixture $input): Response
    {
        return $this->json(['level' => $input->level->value, 'meta' => $input->meta]);
    }

    #[Route('/audit/service', ['GET'], false, 'audit.service')]
    public function withReadonlyService(AppConfig $appConfig): Response
    {
        return $this->json(['env' => $appConfig->environment]);
    }

    #[Route('/audit/user-limited', ['GET'], false, 'audit.user.limited')]
    #[Authenticated('bearer')]
    #[RateLimit(limit: 1, window: 60, key: RateLimitKey::User)]
    public function userLimited(): Response
    {
        return $this->json(['ok' => true]);
    }
}

final class NeoFrameworkAuditFixesTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        InMemoryRateLimitStore::reset();
        Config::reset();
    }

    protected function tearDown(): void
    {
        Config::reset();
        parent::tearDown();
    }

    public function testCryptographyAuthenticatesIvAndEncryptsZero(): void
    {
        $encKey = base64_encode(random_bytes(32));
        $macKey = base64_encode(random_bytes(32));
        Config::setRepository(new ConfigRepository(sys_get_temp_dir(), [
            'crypto' => ['encryption_key' => $encKey, 'authentication_key' => $macKey],
        ], false));

        $encryptedZero = Criptrografy::encrypt('0');
        self::assertNotNull($encryptedZero);
        self::assertSame('0', Criptrografy::decrypt($encryptedZero));

        $encrypted = Criptrografy::encrypt('dados-secretos-0123456789');
        self::assertNotNull($encrypted);
        self::assertSame('dados-secretos-0123456789', Criptrografy::decrypt($encrypted));

        // Alterar o 1º byte (IV) deve invalidar o HMAC (proteção contra CBC bit-flipping).
        $raw = base64_decode(strtr($encrypted, '-_', '+/') . str_repeat('=', (4 - strlen($encrypted) % 4) % 4), true);
        self::assertIsString($raw);
        $raw[0] = chr(ord($raw[0]) ^ 0xFF);
        $tampered = rtrim(strtr(base64_encode($raw), '+/', '-_'), '=');
        self::assertNull(Criptrografy::decrypt($tampered));
    }

    public function testConfigRepositorySkipsRoutesContainerEventsAndMiddlewareFiles(): void
    {
        $root = sys_get_temp_dir() . '/neof-cfg-skip-' . bin2hex(random_bytes(4));
        mkdir($root . '/Config', 0775, true);
        try {
            file_put_contents($root . '/Config/app.php', "<?php return ['environment' => 'test', 'url' => ''];");
            file_put_contents($root . '/Config/routes.php', '<?php return static function ($r): void {};');
            file_put_contents($root . '/Config/container.php', '<?php return [\stdClass::class => new \stdClass()];');
            file_put_contents($root . '/Config/events.php', '<?php return [];');
            file_put_contents($root . '/Config/middleware.config.php', '<?php return [new \stdClass()];');

            $repo = ConfigRepository::fromRoot($root, false);
            $repo->cache();

            self::assertSame('test', $repo->get('app.environment'));
            self::assertFileExists($repo->cacheFile());
        } finally {
            foreach (glob($root . '/Config/*.php') ?: [] as $f) @unlink($f);
            @unlink($root . '/Cache/config.php');
            @rmdir($root . '/Cache');
            @rmdir($root . '/Config');
            @rmdir($root);
        }
    }

    public function testUrlGeneratorExpandsOptionalRegexAndSignAbsoluteValidates(): void
    {
        $compiled = RouteCompiler::compile((new AttributeLoader())->load([AuditControllerFixture::class]));
        $urls = new UrlGenerator($compiled['named'], '', 'https://app.example');
        $signer = new SignedUrlGenerator($urls, str_repeat('k', 32), new FakeClock(1000));

        self::assertSame('/audit/posts/3', $urls->path('audit.posts', ['page' => 3]));
        self::assertSame('/audit/posts', $urls->path('audit.posts'));

        $signedAbs = $signer->signAbsolute('audit.posts', ['page' => 2], [], 60);
        self::assertStringStartsWith('https://app.example/audit/posts/2?', $signedAbs);
        self::assertTrue($signer->isValid($signedAbs));
    }

    public function testArgumentResolverInjectsReadonlyServiceAndCastsIntBackedEnumAndAssocArray(): void
    {
        $config = new ConfigRepository(sys_get_temp_dir(), ['app' => ['environment' => 'test', 'url' => '']], false);
        $container = (new ContainerBuilder())->addDefinitions([
            AppConfig::class => AppConfig::from($config),
        ])->build();

        $client = TestClient::forControllers([AuditControllerFixture::class], container: $container);

        $client->getJson('/audit/service')->assertOk()->assertJsonPath('env', 'test');
        $client->getJson('/audit/enum/2')->assertOk()->assertJsonPath('level', 2);
        $client->postJson('/audit/dto', ['level' => '1', 'meta' => ['foo' => 'bar']])
            ->assertOk()
            ->assertJsonPath('level', 1)
            ->assertJsonPath('meta.foo', 'bar');

        self::assertFalse(DtoBinder::supports(AuditServiceFixture::class));
    }

    public function testRateLimitUserKeyUsesAuthenticatedIdentity(): void
    {
        $userA = new SimpleIdentity('user-a');
        $userB = new SimpleIdentity('user-b');
        $guard = new BearerTokenGuard(new InMemoryTokenRepository(), new AuthUsersFixture(['user-a' => $userA, 'user-b' => $userB]));
        $tokenA = $guard->issue($userA, new \DateTimeImmutable('+1 hour'))['token'];
        $tokenB = $guard->issue($userB, new \DateTimeImmutable('+1 hour'))['token'];

        $container = (new ContainerBuilder())->addDefinitions([
            GuardRegistry::class => new GuardRegistry($guard),
            RateLimiterInterface::class => new FixedWindowRateLimiter(new InMemoryRateLimitStore(), new FakeClock(100)),
        ])->build();

        $client = TestClient::forControllers([AuditControllerFixture::class], container: $container);

        // User A estoura seu limite (1), mas User B continua passando no próprio balde.
        $client->withHeader('Authorization', 'Bearer ' . $tokenA)->getJson('/audit/user-limited')->assertOk();
        $client->withHeader('Authorization', 'Bearer ' . $tokenA)->getJson('/audit/user-limited')->assertStatus(429);
        $client->withHeader('Authorization', 'Bearer ' . $tokenB)->getJson('/audit/user-limited')->assertOk();
    }

    public function testCorsDoesNotHijackNonCorsOptionsAndResponsePreservesImmutability(): void
    {
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            {
                return (new Response(204))->withHeader('Allow', 'GET, OPTIONS');
            }
        };

        $nonCors = (new Cors())->process(new Request('OPTIONS', '/'), $handler);
        self::assertSame('GET, OPTIONS', $nonCors->getHeaderLine('Allow'));
        self::assertSame('', $nonCors->getHeaderLine('Access-Control-Allow-Methods'));

        $base = new Response();
        $a = $base->text('hello');
        $b = $base->json(['ok' => true]);
        self::assertSame('', $base->getContent());
        self::assertSame('hello', $a->getContent());
        self::assertSame('{"ok":true}', $b->getContent());
    }

    public function testConfigValidationRejectsUnsafeCorsAndSessionCombinations(): void
    {
        $this->expectException(\NeoFramework\Core\Config\ConfigurationException::class);
        CorsConfig::from(new ConfigRepository(sys_get_temp_dir(), [
            'cors' => ['enabled' => true, 'allowed_origins' => ['*'], 'allow_credentials' => true],
        ], false));
    }

    public function testSessionConfigRejectsSameSiteNoneWithoutSecure(): void
    {
        $this->expectException(\NeoFramework\Core\Config\ConfigurationException::class);
        SessionConfig::from(new ConfigRepository(sys_get_temp_dir(), [
            'session' => ['same_site' => 'None', 'secure' => false],
        ], false));
    }

    public function testGdImageProcessorHandlesPalettePngWithoutScaling(): void
    {
        $palette = imagecreate(40, 30);
        self::assertNotFalse($palette);
        $bg = imagecolorallocate($palette, 255, 0, 0);
        imagefilledrectangle($palette, 0, 0, 39, 29, $bg);
        ob_start();
        imagepng($palette);
        $bytes = (string) ob_get_clean();

        $out = (new GdImageProcessor())->process(Utils::streamFor($bytes), 200, 200);
        $out->rewind();
        $info = getimagesizefromstring($out->getContents());
        self::assertIsArray($info);
        self::assertSame('image/webp', $info['mime']);
        self::assertSame(40, $info[0]);
    }

    public function testRoadRunnerSessionBridgeSetsSecureOnHttpsAndExpiresCookieOnLogout(): void
    {
        $bridge = new SessionBridge();

        // Requisição stateless que não toca em Session::* não deve abrir sessão nem emitir Set-Cookie.
        $statelessRequest = new Request('GET', 'https://app.example/json');
        $bridge->open($statelessRequest);
        $statelessResponse = $bridge->close(new Response(200));
        self::assertSame('', $statelessResponse->getHeaderLine('Set-Cookie'));
        self::assertSame(PHP_SESSION_NONE, session_status());

        // Requisição que escreve na sessão abre sob demanda e emite cookie Secure em HTTPS.
        $httpsRequest = new Request('GET', 'https://app.example/login');
        $bridge->open($httpsRequest);
        Session::set('user_id', 42);
        $response = $bridge->close(new Response(200));
        $setCookie = $response->getHeaderLine('Set-Cookie');
        self::assertStringContainsString('Secure', $setCookie);

        // Extrai o id gerado e valida que rota stateless com cookie existente não destrói a sessão.
        preg_match('/^[^=]+=([^;]+)/', $setCookie, $m);
        self::assertNotEmpty($m[1] ?? '');

        $bridge->open((new Request('GET', 'https://app.example/json'))->withCookieParams([session_name() => $m[1]]));
        $stillStateless = $bridge->close(new Response(200));
        self::assertSame('', $stillStateless->getHeaderLine('Set-Cookie'));

        // Simula logout (Session::destroy()) e valida expiração do cookie.
        $logoutRequest = (new Request('POST', 'https://app.example/logout'))
            ->withCookieParams([session_name() => $m[1]]);
        $bridge->open($logoutRequest);
        Session::destroy();
        $logoutResponse = $bridge->close(new Response(204));
        self::assertStringContainsString('Max-Age=0', $logoutResponse->getHeaderLine('Set-Cookie'));
    }

    public function testStringStreamImplementsPsr7Contract(): void
    {
        $stream = new \NeoFramework\Core\Http\StringStream('{"message":"Hello, World!"}');
        self::assertSame(27, $stream->getSize());
        self::assertTrue($stream->isSeekable());
        self::assertTrue($stream->isReadable());
        self::assertTrue($stream->isWritable());
        self::assertSame('{"message":', $stream->read(11));
        self::assertSame(11, $stream->tell());
        self::assertSame('"Hello, World!"}', $stream->getContents());
        self::assertTrue($stream->eof());
        self::assertSame('', $stream->getContents());
        self::assertSame('', $stream->read(0));

        $stream->rewind();
        self::assertSame(0, $stream->tell());
        self::assertSame('{"message":"Hello, World!"}', (string) $stream);

        $stream->seek(2, SEEK_CUR);
        self::assertSame(2, $stream->tell());
        $stream->write('XX');
        self::assertSame('{"XXssage":"Hello, World!"}', (string) $stream);
        self::assertSame(0, $stream->write(''));

        $stream->seek(0, SEEK_END);
        self::assertSame(1, $stream->write('!'));
        self::assertSame(28, $stream->getSize());

        $stream->seek(30, SEEK_SET);
        self::assertSame(1, $stream->write('Z'));
        self::assertSame(31, $stream->getSize());

        self::assertIsArray($stream->getMetadata());
        self::assertTrue($stream->getMetadata('readable'));
        self::assertNull($stream->getMetadata('unknown'));

        $stream->close();
        self::assertNull($stream->getSize());
        self::assertSame('', (string) $stream);
        self::assertFalse($stream->isSeekable());
        self::assertFalse($stream->isReadable());
        self::assertFalse($stream->isWritable());
        self::assertTrue($stream->eof());

        foreach ([
            static fn () => $stream->tell(),
            static fn () => $stream->seek(0),
            static fn () => $stream->write('a'),
            static fn () => $stream->read(1),
            static fn () => $stream->getContents(),
        ] as $call) {
            try {
                $call();
                self::fail('Esperava RuntimeException em stream detached.');
            } catch (\RuntimeException) {
                self::addToAssertionCount(1);
            }
        }

        $s2 = new \NeoFramework\Core\Http\StringStream('abc');
        try {
            $s2->seek(-1);
            self::fail('Esperava RuntimeException em offset negativo.');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }
        try {
            $s2->seek(0, 999);
            self::fail('Esperava InvalidArgumentException em whence inválido.');
        } catch (\InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
        try {
            $s2->read(-1);
            self::fail('Esperava RuntimeException em tamanho negativo.');
        } catch (\RuntimeException) {
            self::addToAssertionCount(1);
        }
    }

    public function testRuntimeDoctorInspectEnvironmentChecksGeneralHealth(): void
    {
        $root = sys_get_temp_dir() . '/neof-doc-' . bin2hex(random_bytes(4));
        mkdir($root . '/Logs', 0775, true);
        try {
            $checks = RuntimeDoctor::inspectEnvironment(ConfigRepository::fromRoot($root, false), $root);
            $ids = array_column($checks, 'id');
            self::assertContains('php', $ids);
            self::assertContains('extensions', $ids);
            self::assertContains('config', $ids);
            self::assertFalse(RuntimeDoctor::hasErrors($checks));
        } finally {
            @rmdir($root . '/Logs');
            @rmdir($root);
        }
    }

    public function testCsrfMiddlewareReadsFormBodyOnGenericPsr7Requests(): void
    {
        $token = Session::regenerateCsrfToken();
        $request = (new \GuzzleHttp\Psr7\ServerRequest('POST', '/submit'))
            ->withParsedBody(['CSRF_TOKEN' => $token])
            ->withAttribute(\NeoFramework\Core\Http\RequestAttributes::ROUTE, new \NeoFramework\Core\Routing\RouteDefinition('/submit', ['POST'], AuditControllerFixture::class, 'dto', null, true));

        $ok = (new Csrf())->process($request, new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface { return new Response(200); }
        });

        self::assertSame(200, $ok->getStatusCode());
    }
}
