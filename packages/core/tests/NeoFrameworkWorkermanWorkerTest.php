<?php

declare(strict_types=1);

namespace Tests;

use DI\ContainerBuilder;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Application;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\HttpKernel;
use NeoFramework\Core\Response;
use NeoFramework\Core\Routing\AttributeLoader;
use NeoFramework\Core\Routing\Matcher;
use NeoFramework\Core\Routing\RouteCompiler;
use NeoFramework\Core\Runtime\WorkermanWorker;
use NeoFramework\Core\Session;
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
}
