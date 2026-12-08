<?php

declare(strict_types=1);

namespace Tests;

use DI\ContainerBuilder;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Application;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\HttpKernel;
use NeoFramework\Core\Request;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\AttributeLoader;
use NeoFramework\Core\Routing\Matcher;
use NeoFramework\Core\Routing\RouteCompiler;
use NeoFramework\Core\Runtime\SwooleServerRequest;
use NeoFramework\Core\Runtime\SwooleWorker;
use NeoFramework\Core\Session;
use NeoFramework\Core\Url;
use PHPUnit\Framework\TestCase;

final class SwooleControllerFixture extends Controller
{
    #[Route('/sw/json', ['GET'])]
    public function jsonAction(): Response
    {
        return $this->json(['message' => 'Hello, Swoole!']);
    }

    #[Route('/sw/req', ['POST'], false)]
    public function reqHelperAction(Request $request): Response
    {
        return $this->json([
            'q_arg' => $request->get('q'),
            'q_helper' => $this->req()->get('q'),
            'json' => $this->req()->getBodyAsJson(true),
            'url_query' => Url::getUriQuery(),
            'scheme' => $request->getUri()->getScheme(),
            'host' => $request->getUri()->getHost(),
            'port' => $request->getUri()->getPort(),
            'proto' => $request->getProtocolVersion(),
        ]);
    }

    #[Route('/sw/session-and-cookie', ['GET'])]
    public function sessionAndCookieAction(): Response
    {
        $count = (int) (Session::get('sw.count') ?? 0) + 1;
        Session::set('sw.count', $count);

        return $this->json(['count' => $count])->withCookie('theme', 'dark');
    }

    #[Route('/sw/logout', ['POST'], false)]
    public function logoutAction(): Response
    {
        Session::destroy();

        return new Response(204);
    }

    #[Route('/sw/boom', ['GET'])]
    public function boomAction(): Response
    {
        throw new \RuntimeException('swoole boom');
    }

    #[Route('/sw/regenerate', ['POST'], false)]
    public function regenerateAction(): Response
    {
        $oldId = Session::getId();
        Session::set('role', 'admin');
        Session::regenerateId(true);

        return $this->json([
            'oldId' => $oldId,
            'newId' => Session::getId(),
            'role' => Session::get('role'),
            'csrf' => Session::getCsrfToken(),
        ]);
    }
}

final class SwooleRequestStub
{
    /**
     * @param array<string,mixed> $server
     * @param array<string,mixed> $header
     * @param array<string,string> $cookie
     * @param array<string,mixed> $get
     * @param array<string,mixed> $post
     * @param array<string,mixed> $files
     */
    public function __construct(
        public array $server = ['request_method' => 'GET', 'request_uri' => '/', 'remote_addr' => '127.0.0.1'],
        public array $header = ['host' => '127.0.0.1:8082'],
        public array $cookie = [],
        public array $get = [],
        public array $post = [],
        public array $files = [],
        private readonly string $rawBody = '',
    ) {
    }

    public function rawContent(): string
    {
        return $this->rawBody;
    }
}

final class SwooleResponseStub
{
    public int $statusCode = 200;
    /** @var array<string,string|list<string>> */
    public array $headers = [];
    public string $body = '';

    public function status(int $code): void
    {
        $this->statusCode = $code;
    }

    /** @param string|list<string> $value */
    public function header(string $name, string|array $value): void
    {
        $this->headers[$name] = $value;
    }

    public function end(string $body = ''): void
    {
        $this->body = $body;
    }
}

final class NeoFrameworkSwooleWorkerTest extends TestCase
{
    protected function tearDown(): void
    {
        Config::reset();
        parent::tearDown();
    }

    private function application(): Application
    {
        $routes = RouteCompiler::compile((new AttributeLoader())->load([SwooleControllerFixture::class]));

        return new Application(new HttpKernel((new ContainerBuilder())->build(), new Matcher($routes)));
    }

    public function testStatelessRequestDoesNotStartSessionOrEmitCookie(): void
    {
        $worker = new SwooleWorker($this->application());
        $res = new SwooleResponseStub();

        $worker->handleNative(
            new SwooleRequestStub(server: ['request_method' => 'GET', 'request_uri' => '/sw/json', 'remote_addr' => '127.0.0.1']),
            $res,
        );

        self::assertSame(200, $res->statusCode);
        self::assertSame('{"message":"Hello, Swoole!"}', $res->body);
        self::assertArrayNotHasKey('Set-Cookie', $res->headers);
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testLazySessionMergesWithControllerCookieAndIsolatesClients(): void
    {
        $worker = new SwooleWorker($this->application());

        // Cliente 1 inicia sessão E seta cookie próprio -> ambos Set-Cookie preservados
        $res1 = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(server: ['request_method' => 'GET', 'request_uri' => '/sw/session-and-cookie', 'remote_addr' => '127.0.0.1']),
            $res1,
        );
        self::assertSame('{"count":1}', $res1->body);
        self::assertIsArray($res1->headers['Set-Cookie']);
        self::assertCount(2, $res1->headers['Set-Cookie']);
        self::assertStringStartsWith('theme=dark', $res1->headers['Set-Cookie'][0]);
        preg_match('/^[^=]+=([^;]+)/', $res1->headers['Set-Cookie'][1], $m);
        $sid1 = $m[1];

        // Cliente 1 avança contador
        $res2 = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: ['request_method' => 'GET', 'request_uri' => '/sw/session-and-cookie', 'remote_addr' => '127.0.0.1'],
                cookie: [session_name() => $sid1],
            ),
            $res2,
        );
        self::assertSame('{"count":2}', $res2->body);

        // Cliente 1 faz logout -> expira cookie
        $res3 = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: ['request_method' => 'POST', 'request_uri' => '/sw/logout', 'remote_addr' => '127.0.0.1'],
                cookie: [session_name() => $sid1],
            ),
            $res3,
        );
        self::assertSame(204, $res3->statusCode);
        self::assertStringContainsString('Max-Age=0', (string) ($res3->headers['Set-Cookie'] ?? ''));
    }

    public function testTrustedProxiesGateXForwardedProtoAndReqHelperWorks(): void
    {
        $worker = new SwooleWorker($this->application());

        // Sem TRUSTED_PROXIES: X-Forwarded-Proto: https DEVE ser ignorado
        Config::setRepository(new ConfigRepository(sys_get_temp_dir(), ['http' => ['trusted_proxies' => []]]));
        $resUntrusted = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: [
                    'request_method' => 'POST',
                    'request_uri' => '/sw/req',
                    'query_string' => 'q=neo',
                    'remote_addr' => '203.0.113.10',
                    'server_protocol' => 'HTTP/1.0',
                ],
                header: ['host' => '[::1]:8082', 'x-forwarded-proto' => 'https', 'content-type' => 'application/json'],
                get: ['q' => 'neo'],
                rawBody: '{"ok":true}',
            ),
            $resUntrusted,
        );
        self::assertSame(200, $resUntrusted->statusCode);
        $data = json_decode($resUntrusted->body, true);
        self::assertSame('http', $data['scheme']);
        self::assertSame('[::1]', $data['host']);
        self::assertSame(8082, $data['port']);
        self::assertSame('1.0', $data['proto']);
        self::assertSame('neo', $data['q_arg']);
        self::assertSame('neo', $data['q_helper']);
        self::assertSame('q=neo', $data['url_query']);
        self::assertSame(['ok' => true], $data['json']);

        // Com TRUSTED_PROXIES contendo o IP do proxy: X-Forwarded-Proto: https é aceito
        Config::setRepository(new ConfigRepository(sys_get_temp_dir(), ['http' => ['trusted_proxies' => ['10.0.0.5']]]));
        $resTrusted = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: [
                    'request_method' => 'POST',
                    'request_uri' => '/sw/req',
                    'query_string' => 'q=ok',
                    'remote_addr' => '10.0.0.5',
                ],
                header: ['host' => 'api.example.com', 'x-forwarded-proto' => 'https'],
                get: ['q' => 'ok'],
            ),
            $resTrusted,
        );
        self::assertSame(200, $resTrusted->statusCode);
        self::assertSame('https', json_decode($resTrusted->body, true)['scheme']);
    }

    public function testMalformedHostReturns400AndExceptionDoesNotPoisonWorker(): void
    {
        $worker = new SwooleWorker($this->application());

        $badRes = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: ['request_method' => 'GET', 'request_uri' => '/sw/json', 'remote_addr' => '127.0.0.1'],
                header: ['host' => 'evil.com/path'],
            ),
            $badRes,
        );
        self::assertSame(400, $badRes->statusCode);

        $boomRes = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(server: ['request_method' => 'GET', 'request_uri' => '/sw/boom', 'remote_addr' => '127.0.0.1']),
            $boomRes,
        );
        self::assertSame(500, $boomRes->statusCode);

        $okRes = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(server: ['request_method' => 'GET', 'request_uri' => '/sw/json', 'remote_addr' => '127.0.0.1']),
            $okRes,
        );
        self::assertSame(200, $okRes->statusCode);
    }

    public function testSwooleServerRequestValidatesHeadersAndParsedBody(): void
    {
        $stub = new SwooleRequestStub(header: ['host' => 'example.com', 'x-test' => '1'], rawBody: 'hello');
        $req = new SwooleServerRequest($stub, $stub->header, 'POST', 'https', 'example.com', null, '/a', '', '/a', '127.0.0.1');

        self::assertSame('hello', (string) $req->getBody());
        self::assertSame('1', $req->getHeaderLine('X-Test'));
        self::assertSame('v1, v2', $req->withHeader('X-A', 'v1')->withAddedHeader('X-A', 'v2')->getHeaderLine('x-a'));

        $this->expectException(\InvalidArgumentException::class);
        $req->withHeader("Bad\r\nHeader", 'val');
    }

    public function testCoroutineSessionStoreIsolatesClientsWithoutTouchingNativeSession(): void
    {
        $store = new \NeoFramework\Core\Session\InMemorySessionStore();
        $worker = new SwooleWorker($this->application(), sessionStore: $store);

        // Cliente 1 inicia sessão e define cookie próprio sem tocar em $_SESSION / session_start()
        $res1 = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(server: ['request_method' => 'GET', 'request_uri' => '/sw/session-and-cookie', 'remote_addr' => '127.0.0.1']),
            $res1,
        );
        self::assertSame(200, $res1->statusCode);
        self::assertSame('{"count":1}', $res1->body);
        self::assertSame(PHP_SESSION_NONE, session_status());
        self::assertIsArray($res1->headers['Set-Cookie']);
        self::assertCount(2, $res1->headers['Set-Cookie']);
        preg_match('/^[^=]+=([^;]+)/', $res1->headers['Set-Cookie'][1], $m1);
        $sid1 = $m1[1];

        // Cliente 2 (sem cookie) recebe outra sessão totalmente isolada
        $res2 = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(server: ['request_method' => 'GET', 'request_uri' => '/sw/session-and-cookie', 'remote_addr' => '127.0.0.1']),
            $res2,
        );
        self::assertSame('{"count":1}', $res2->body);
        self::assertIsArray($res2->headers['Set-Cookie']);
        preg_match('/^[^=]+=([^;]+)/', $res2->headers['Set-Cookie'][1], $m2);
        $sid2 = $m2[1];
        self::assertNotSame($sid1, $sid2);

        // Cliente 1 continua na sua sessão (count=2)
        $res1b = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: ['request_method' => 'GET', 'request_uri' => '/sw/session-and-cookie', 'remote_addr' => '127.0.0.1'],
                cookie: [session_name() => $sid1],
            ),
            $res1b,
        );
        self::assertSame('{"count":2}', $res1b->body);

        // Regeneração de ID descarta o antigo no store e emite novo Set-Cookie
        $resRegen = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: ['request_method' => 'POST', 'request_uri' => '/sw/regenerate', 'remote_addr' => '127.0.0.1'],
                cookie: [session_name() => $sid1],
            ),
            $resRegen,
        );
        $regenData = json_decode($resRegen->body, true);
        self::assertSame($sid1, $regenData['oldId']);
        self::assertNotSame($sid1, $regenData['newId']);
        self::assertSame('admin', $regenData['role']);
        self::assertNotEmpty($regenData['csrf']);
        self::assertNull($store->read($sid1));
        self::assertNotNull($store->read($regenData['newId']));

        // Logout remove sessão do store e expira cookie
        $resOut = new SwooleResponseStub();
        $worker->handleNative(
            new SwooleRequestStub(
                server: ['request_method' => 'POST', 'request_uri' => '/sw/logout', 'remote_addr' => '127.0.0.1'],
                cookie: [session_name() => $regenData['newId']],
            ),
            $resOut,
        );
        self::assertSame(204, $resOut->statusCode);
        self::assertNull($store->read($regenData['newId']));
        self::assertStringContainsString('Max-Age=0', (string) ($resOut->headers['Set-Cookie'] ?? ''));
        self::assertSame(PHP_SESSION_NONE, session_status());
    }

    public function testFileSessionStorePersistsAndDestroysAtomically(): void
    {
        $dir = sys_get_temp_dir() . '/neof-file-sess-' . bin2hex(random_bytes(4));
        $store = new \NeoFramework\Core\Session\FileSessionStore($dir);
        $sid = bin2hex(random_bytes(16));

        try {
            self::assertNull($store->read($sid));
            $store->write($sid, ['neof_user' => 42], 60);
            self::assertSame(['neof_user' => 42], $store->read($sid));

            $store->destroy($sid);
            self::assertNull($store->read($sid));
        } finally {
            @rmdir($dir);
        }
    }
}
