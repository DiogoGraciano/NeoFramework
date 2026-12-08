<?php

declare(strict_types=1);

namespace Tests;

use DI\ContainerBuilder;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Application;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Attributes\RouteHost;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\HttpKernel;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\AttributeLoader;
use NeoFramework\Core\Routing\Matcher;
use NeoFramework\Core\Routing\RouteCompiler;
use NeoFramework\Core\Runtime\WorkermanWorker;
use NeoFramework\Core\Session;
use NeoFramework\Core\Url;
use PHPUnit\Framework\TestCase;

final class WorkermanControllerFixture extends Controller
{
    #[Route('/wm/json', ['GET'])]
    public function jsonAction(): Response
    {
        return $this->json(['message' => 'Hello, World!']);
    }

    #[Route('/wm/query', ['GET'])]
    public function queryAction(): Response
    {
        return $this->json(['q' => $this->request->getQueryParams()['q'] ?? null]);
    }

    #[Route('/wm/session', ['GET'])]
    public function sessionAction(): Response
    {
        $count = (int) (Session::get('wm.count') ?? 0) + 1;
        Session::set('wm.count', $count);

        return $this->json(['count' => $count]);
    }

    #[Route('/wm/logout', ['POST'], false)]
    public function logoutAction(): Response
    {
        Session::destroy();

        return new Response(204);
    }

    #[Route('/wm/boom', ['GET'])]
    public function boomAction(): Response
    {
        throw new \RuntimeException('workerman boom');
    }

    #[Route('/wm/host', ['GET'])]
    public function hostAction(): Response
    {
        $uri = $this->request->getUri();

        return $this->json([
            'host' => $uri->getHost(),
            'port' => $uri->getPort(),
            'scheme' => $uri->getScheme(),
            'uri' => (string) $uri,
        ]);
    }

    #[Route('/wm/req-helper', ['POST'], false)]
    public function reqHelperAction(Request $request): Response
    {
        return $this->json([
            'q_arg' => $request->get('q'),
            'q_helper' => $this->req()->get('q'),
            'json' => $this->req()->getBodyAsJson(true),
            'url_query' => Url::getUriQuery(),
        ]);
    }

    #[Route('/wm/cookie-and-session', ['GET'])]
    public function cookieAndSessionAction(): Response
    {
        Session::set('k', 'v');

        return $this->json(['ok' => true])->withHeader('set-cookie', 'a=1; Path=/');
    }
}

final class FactoryControllerFixture extends Controller
{
    public static int $instances = 0;
    public int $id;

    public function __construct()
    {
        parent::__construct();
        $this->id = ++self::$instances;
    }

    #[Route('/wm/factory', ['GET'])]
    public function index(): Response
    {
        return $this->json(['instance' => $this->id]);
    }
}

#[RouteHost('[::1]')]
final class Ipv6HostControllerFixture extends Controller
{
    #[Route('/wm/ipv6-only', ['GET'])]
    public function index(): Response
    {
        return $this->json(['ipv6' => true]);
    }
}

final class WorkermanConnectionStub
{
    /** @var list<object> */
    public array $sent = [];

    public function getRemoteIp(): string
    {
        return '127.0.0.1';
    }

    public function send(object $response): void
    {
        $this->sent[] = $response;
    }
}

final class WorkermanRequestStub
{
    /**
     * @param array<string,string> $headers
     * @param array<string,string> $cookies
     * @param array<string,mixed> $query
     * @param array<string,mixed> $post
     */
    public function __construct(
        private readonly string $method = 'GET',
        private readonly string $uri = '/',
        private readonly array $headers = ['host' => '127.0.0.1:8080'],
        private readonly array $cookies = [],
        private readonly array $query = [],
        private readonly array $post = [],
        private readonly string $body = '',
    ) {
    }

    public function method(): string { return $this->method; }
    public function uri(): string { return $this->uri; }
    /** @return array<string,string> */
    public function header(): array { return $this->headers; }
    /** @return array<string,string> */
    public function cookie(): array { return $this->cookies; }
    /** @return array<string,mixed> */
    public function get(): array { return $this->query; }
    /** @return array<string,mixed> */
    public function post(): array { return $this->post; }
    public function rawBody(): string { return $this->body; }
    /** @return array<string,mixed> */
    public function file(): array { return []; }
}

final class NeoFrameworkWorkermanWorkerTest extends TestCase
{
    private function application(): Application
    {
        $routes = RouteCompiler::compile((new AttributeLoader())->load([WorkermanControllerFixture::class]));

        return new Application(new HttpKernel((new ContainerBuilder())->build(), new Matcher($routes)));
    }

    public function testStatelessRequestDoesNotStartSessionOrEmitCookie(): void
    {
        $worker = new WorkermanWorker($this->application());
        $conn = new WorkermanConnectionStub();

        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/json'));

        self::assertCount(1, $conn->sent);
        $res = $conn->sent[0];
        self::assertSame(200, $res->status);
        self::assertSame('{"message":"Hello, World!"}', $res->body);
        self::assertArrayNotHasKey('Set-Cookie', $res->headers);
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testQueryParamsArePassedToController(): void
    {
        $worker = new WorkermanWorker($this->application());
        $conn = new WorkermanConnectionStub();

        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/query?q=neo', query: ['q' => 'neo']));

        self::assertSame(200, $conn->sent[0]->status);
        self::assertSame('{"q":"neo"}', $conn->sent[0]->body);
    }

    public function testLazySessionPersistsIsolatesAndExpiresOnLogout(): void
    {
        $worker = new WorkermanWorker($this->application());
        $conn = new WorkermanConnectionStub();

        // Cliente 1 inicia sessão sob demanda
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/session'));
        self::assertSame('{"count":1}', $conn->sent[0]->body);
        $setCookie = $conn->sent[0]->headers['Set-Cookie'] ?? '';
        self::assertIsString($setCookie);
        self::assertMatchesRegularExpression('/^[^=]+=([^;]+)/', $setCookie);
        preg_match('/^[^=]+=([^;]+)/', $setCookie, $m);
        $sid1 = $m[1];

        // Cliente 1 avança contador com cookie
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/session', cookies: [session_name() => $sid1]));
        self::assertSame('{"count":2}', $conn->sent[1]->body);

        // Cliente 2 sem cookie começa do zero (sem vazamento do cliente 1)
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/session'));
        self::assertSame('{"count":1}', $conn->sent[2]->body);

        // Cliente 1 faz rota stateless com cookie existente: NÃO pode expirar o cookie
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/json', cookies: [session_name() => $sid1]));
        self::assertArrayNotHasKey('Set-Cookie', $conn->sent[3]->headers);

        // Cliente 1 continua em 3
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/session', cookies: [session_name() => $sid1]));
        self::assertSame('{"count":3}', $conn->sent[4]->body);

        // Cliente 1 faz logout -> expira cookie com Max-Age=0
        $worker->handleNative($conn, new WorkermanRequestStub('POST', '/wm/logout', cookies: [session_name() => $sid1]));
        self::assertSame(204, $conn->sent[5]->status);
        self::assertStringContainsString('Max-Age=0', (string) ($conn->sent[5]->headers['Set-Cookie'] ?? ''));
    }

    public function testExceptionDoesNotPoisonWorker(): void
    {
        $worker = new WorkermanWorker($this->application());
        $conn = new WorkermanConnectionStub();

        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/boom'));
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/json'));

        self::assertSame(500, $conn->sent[0]->status);
        self::assertSame(200, $conn->sent[1]->status);
        self::assertSame('{"message":"Hello, World!"}', $conn->sent[1]->body);
    }

    public function testServeFailsClearlyWithoutWorkermanInstalled(): void
    {
        $worker = new WorkermanWorker($this->application());

        $this->expectException(\LogicException::class);
        $this->expectExceptionMessage('workerman/workerman');
        $worker->serve();
    }

    public function testWorkermanServerRequestAndSimpleUriImplementPsr7Immutability(): void
    {
        $stub = new WorkermanRequestStub(
            method: 'POST',
            uri: '/wm/query?q=neo',
            headers: ['host' => 'example.com:8443', 'x-custom' => 'abc'],
            cookies: ['a' => '1'],
            query: ['q' => 'neo'],
            post: ['name' => 'diogo'],
            body: '{"ok":true}',
        );
        $req = new \NeoFramework\Core\Runtime\WorkermanServerRequest(
            $stub,
            'POST',
            'https',
            'example.com',
            8443,
            '/wm/query',
            'q=neo',
            '/wm/query?q=neo',
            '10.0.0.1',
        );

        self::assertSame('POST', $req->getMethod());
        self::assertSame('1.1', $req->getProtocolVersion());
        self::assertSame('/wm/query?q=neo', $req->getRequestTarget());
        self::assertSame('abc', $req->getHeaderLine('X-Custom'));
        self::assertTrue($req->hasHeader('x-custom'));
        self::assertSame(['abc'], $req->getHeader('X-Custom'));
        self::assertSame(['q' => 'neo'], $req->getQueryParams());
        self::assertSame(['a' => '1'], $req->getCookieParams());
        self::assertSame(['name' => 'diogo'], $req->getParsedBody());
        self::assertSame('{"ok":true}', (string) $req->getBody());
        self::assertSame('10.0.0.1', $req->getServerParams()['REMOTE_ADDR']);

        $uri = $req->getUri();
        self::assertSame('https://example.com:8443/wm/query?q=neo', (string) $uri);
        self::assertSame('https://example.com/other?x=1#top', (string) $uri->withPort(443)->withPath('/other')->withQuery('x=1')->withFragment('top'));

        $modified = $req->withHeader('X-New', 'v1')->withAddedHeader('X-New', 'v2')->withAttribute('k', 'v');
        self::assertFalse($req->hasHeader('X-New'));
        self::assertNull($req->getAttribute('k'));
        self::assertSame('v1, v2', $modified->getHeaderLine('x-new'));
        self::assertSame('v', $modified->getAttribute('k'));
        self::assertNull($modified->withoutAttribute('k')->getAttribute('k'));
        self::assertFalse($modified->withoutHeader('X-New')->hasHeader('X-New'));
    }

    public function testSimpleUriEnforcesRfc3986EncodingAndCompositionRules(): void
    {
        // Preserva path vazio no construtor
        $emptyPath = new \NeoFramework\Core\Http\SimpleUri('https', 'example.com', null, '');
        self::assertSame('', $emptyPath->getPath());
        self::assertSame('https://example.com', (string) $emptyPath);

        // Authority presente + path relativo -> prefixa '/' na composição
        self::assertSame(
            'https://example.com/api/users',
            (string) $emptyPath->withPath('api/users'),
        );

        // Sem authority + path começando com '//' -> colapsa para '/' evitando open redirect
        $noAuth = new \NeoFramework\Core\Http\SimpleUri('', '', null, '//evil.com/phish');
        self::assertSame('/evil.com/phish', (string) $noAuth);

        // Percent-encoding em path, query, fragment e userInfo preservando %XX válidos
        $encoded = $emptyPath
            ->withUserInfo('joão silva', 'p@ss:1')
            ->withPath('/usuários/joão%20silva/100%25/50%?a=1')
            ->withQuery('q=olá mundo&x=100%#frag')
            ->withFragment('seção 1');

        self::assertSame('jo%C3%A3o%20silva:p%40ss%3A1', $encoded->getUserInfo());
        self::assertSame('/usu%C3%A1rios/jo%C3%A3o%20silva/100%25/50%25%3Fa=1', $encoded->getPath());
        self::assertSame('q=ol%C3%A1%20mundo&x=100%25%23frag', $encoded->getQuery());
        self::assertSame('se%C3%A7%C3%A3o%201', $encoded->getFragment());

        // IPv6 literal válido com porta
        $ipv6 = new \NeoFramework\Core\Http\SimpleUri('http', '[::1]', 8080, '/status');
        self::assertSame('[::1]', $ipv6->getHost());
        self::assertSame(8080, $ipv6->getPort());
        self::assertSame('http://[::1]:8080/status', (string) $ipv6);

        // Porta padrão removida ao trocar scheme
        self::assertNull($ipv6->withPort(443)->withScheme('https')->getPort());
    }

    public function testSimpleUriRejectsInvalidPortSchemeAndHost(): void
    {
        $uri = new \NeoFramework\Core\Http\SimpleUri('http', 'example.com');

        foreach ([0, -1, 65536] as $badPort) {
            try {
                $uri->withPort($badPort);
                self::fail("Expected InvalidArgumentException for port {$badPort}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['1http', 'ht tp', 'http:'] as $badScheme) {
            try {
                $uri->withScheme($badScheme);
                self::fail("Expected InvalidArgumentException for scheme {$badScheme}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        foreach (['evil.com/foo', 'evil.com?x=1', 'evil.com:8080', '[::1', '[not-ipv6]', "evil.com\r\n"] as $badHost) {
            try {
                $uri->withHost($badHost);
                self::fail("Expected InvalidArgumentException for host {$badHost}");
            } catch (\InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function testWorkermanParsesIpv6HostAndRejectsMalformedHostWith400(): void
    {
        $worker = new WorkermanWorker($this->application());
        $conn = new WorkermanConnectionStub();

        // IPv6 com porta e sem porta
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/host', headers: ['host' => '[::1]:8080']));
        $worker->handleNative($conn, new WorkermanRequestStub('GET', '/wm/host', headers: ['host' => '[2001:db8::1]']));

        self::assertSame(200, $conn->sent[0]->status);
        self::assertSame('{"host":"[::1]","port":8080,"scheme":"http","uri":"http:\/\/[::1]:8080\/wm\/host"}', $conn->sent[0]->body);
        self::assertSame(200, $conn->sent[1]->status);
        self::assertSame('{"host":"[2001:db8::1]","port":null,"scheme":"http","uri":"http:\/\/[2001:db8::1]\/wm\/host"}', $conn->sent[1]->body);

        // Hosts malformados devem retornar 400 Bad Request
        $malformedHosts = [
            'evil.com/injected',
            'evil.com:abc',
            'evil.com:99999',
            'evil.com:0',
            '[::1:8080',
            '[not-ipv6]:8080',
            "evil.com\r\nX-Injected: 1",
        ];

        foreach ($malformedHosts as $badHost) {
            $badConn = new WorkermanConnectionStub();
            $worker->handleNative($badConn, new WorkermanRequestStub('GET', '/wm/json', headers: ['host' => $badHost]));
            self::assertSame(400, $badConn->sent[0]->status, "Expected 400 for malformed Host: {$badHost}");
        }
    }

    public function testWorkermanSecurityAndCompatFixes(): void
    {
        try {
            $worker = new WorkermanWorker($this->application());

            // 1. X-Forwarded-Proto ignorado sem TRUSTED_PROXIES, aceito com TRUSTED_PROXIES
            Config::setRepository(new ConfigRepository(sys_get_temp_dir(), ['http' => ['trusted_proxies' => []]]));
            $c1 = new WorkermanConnectionStub();
            $worker->handleNative($c1, new WorkermanRequestStub('GET', '/wm/host', headers: ['host' => 'app.test', 'x-forwarded-proto' => 'https']));
            self::assertSame('http', json_decode($c1->sent[0]->body, true)['scheme']);

            Config::setRepository(new ConfigRepository(sys_get_temp_dir(), ['http' => ['trusted_proxies' => ['127.0.0.1']]]));
            $c2 = new WorkermanConnectionStub();
            $worker->handleNative($c2, new WorkermanRequestStub('GET', '/wm/host', headers: ['host' => 'app.test', 'x-forwarded-proto' => 'https']));
            self::assertSame('https', json_decode($c2->sent[0]->body, true)['scheme']);

            // 2. Controller::req(), type-hint Request e Url::getUriQuery() funcionam no Workerman
            $c3 = new WorkermanConnectionStub();
            $worker->handleNative($c3, new WorkermanRequestStub(
                method: 'POST',
                uri: '/wm/req-helper?q=abc',
                headers: ['host' => 'app.test', 'content-type' => 'application/json'],
                query: ['q' => 'abc'],
                body: '{"x":42}',
            ));
            self::assertSame(200, $c3->sent[0]->status);
            $payload = json_decode($c3->sent[0]->body, true);
            self::assertSame('abc', $payload['q_arg']);
            self::assertSame('abc', $payload['q_helper']);
            self::assertSame(['x' => 42], $payload['json']);
            self::assertSame('q=abc', $payload['url_query']);

            // 3. appendHeader case-insensitive une `set-cookie` + `Set-Cookie` da sessão em uma única chave
            $c4 = new WorkermanConnectionStub();
            $worker->handleNative($c4, new WorkermanRequestStub('GET', '/wm/cookie-and-session'));
            self::assertArrayHasKey('set-cookie', $c4->sent[0]->headers);
            self::assertArrayNotHasKey('Set-Cookie', $c4->sent[0]->headers);
            self::assertIsArray($c4->sent[0]->headers['set-cookie']);
            self::assertCount(2, $c4->sent[0]->headers['set-cookie']);
        } finally {
            Config::reset();
        }
    }

    public function testActionHandlerRespectsExplicitFactoryAndMatcherNormalizesIpv6Host(): void
    {
        FactoryControllerFixture::$instances = 0;
        $builder = new ContainerBuilder();
        $builder->addDefinitions([
            FactoryControllerFixture::class => \DI\factory(static fn (): FactoryControllerFixture => new FactoryControllerFixture()),
        ]);
        $routes = RouteCompiler::compile((new AttributeLoader())->load([
            FactoryControllerFixture::class,
            Ipv6HostControllerFixture::class,
        ]));
        $app = new Application(new HttpKernel($builder->build(), new Matcher($routes)));

        // PHP-DI factory() em get() ainda faz cache por padrão no PHP-DI, mas
        // com container customizado não-singleton o ActionHandler NÃO pode forçar cache.
        $customContainer = new class implements \Psr\Container\ContainerInterface {
            public function get(string $id): mixed { return new $id(); }
            public function has(string $id): bool { return class_exists($id); }
        };
        $nonSingletonApp = new Application(new HttpKernel($customContainer, new Matcher($routes)));
        $r1 = $nonSingletonApp->handle(new Request('GET', '/wm/factory'));
        $r2 = $nonSingletonApp->handle(new Request('GET', '/wm/factory'));
        self::assertSame('{"instance":1}', (string) $r1->getBody());
        self::assertSame('{"instance":2}', (string) $r2->getBody());

        // Matcher::normalizeHost() remove a porta de IPv6 literal
        $ipv6Match = (new Matcher($routes))->match('GET', '/wm/ipv6-only', '[::1]:8080');
        self::assertSame('found', $ipv6Match->status);

        // Response::__construct() valida nomes de headers contra CRLF injection
        $this->expectException(\InvalidArgumentException::class);
        new Response(200, ["Bad\r\nHeader" => 'x']);
    }
}
