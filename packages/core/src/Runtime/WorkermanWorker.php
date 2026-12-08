<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use GuzzleHttp\Psr7\UploadedFile;
use NeoFramework\Core\Application;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Http\Cookie;
use NeoFramework\Core\Http\StringStream;
use NeoFramework\Core\Request;
use NeoFramework\Core\Session;
use Throwable;

/**
 * Adapter reutilizável para rodar o NeoFramework sobre Workerman (HTTP).
 *
 * Cada processo worker atende uma requisição por vez (modelo sequencial por
 * processo com `reusePort` no kernel), preservando o contrato de isolamento de
 * `RequestScope`, sessão lazy e superglobais sem necessidade de extensão C.
 * Com `ext-event` instalada, o Workerman troca automaticamente o event loop
 * para libevent/epoll.
 */
final class WorkermanWorker
{
    private const SESSION_ID = '/^[A-Za-z0-9,-]{22,256}$/';

    private int $handled = 0;

    public function __construct(
        private readonly Application $application,
        private readonly int $gcEvery = 1000,
    ) {
        if ($gcEvery < 0) {
            throw new \InvalidArgumentException('gcEvery cannot be negative.');
        }
    }

    /**
     * Inicia o servidor HTTP Workerman.
     *
     * O `Application::boot()` é executado em `onWorkerStart` (após o fork de
     * cada worker) para que cada processo filho mantenha suas próprias conexões
     * de banco/cache e estado isolado.
     *
     * @param array<string,mixed> $options Propriedades extras atribuídas ao Workerman\Worker (ex.: `name`, `user`, `group`)
     */
    public function serve(
        string $listen = 'http://0.0.0.0:8080',
        int $workers = 4,
        bool $reusePort = true,
        array $options = [],
    ): void {
        $workerClass = 'Workerman\\Worker';
        if (!class_exists($workerClass)) {
            throw new \LogicException('O pacote workerman/workerman não está instalado. Execute: composer require workerman/workerman');
        }
        if ($workers < 1) {
            throw new \InvalidArgumentException('workers must be at least 1.');
        }

        $worker = new $workerClass($listen);
        $worker->count = $workers;
        $worker->reusePort = $reusePort;
        $worker->name = 'neoframework-workerman';

        foreach ($options as $property => $value) {
            $worker->{$property} = $value;
        }

        $worker->onWorkerStart = function (): void {
            $this->application->boot();
        };

        $worker->onMessage = function (object $connection, object $native): void {
            $this->handleNative($connection, $native);
        };

        $workerClass::runAll();
    }

    /**
     * Processa uma requisição nativa Workerman (útil também em testes sem subir socket).
     */
    public function handleNative(object $connection, object $native): void
    {
        $method = method_exists($native, 'method') ? (string) $native->method() : 'GET';
        $target = method_exists($native, 'uri') ? (string) $native->uri() : '/';
        if ($target === '') {
            $target = '/';
        }

        $rawHeaders = method_exists($native, 'header') ? $native->header() : [];
        $headers = is_array($rawHeaders) ? $rawHeaders : [];

        $rawCookies = method_exists($native, 'cookie') ? $native->cookie() : [];
        $cookies = is_array($rawCookies) ? $rawCookies : [];

        $rawQuery = method_exists($native, 'get') ? $native->get() : [];
        $query = is_array($rawQuery) ? $rawQuery : [];

        $rawPost = method_exists($native, 'post') ? $native->post() : [];
        $post = is_array($rawPost) ? $rawPost : [];

        $rawFiles = method_exists($native, 'file') ? $native->file() : [];
        $files = is_array($rawFiles) ? $rawFiles : [];

        $host = (string) ($headers['host'] ?? '127.0.0.1');
        $scheme = strtolower((string) ($headers['x-forwarded-proto'] ?? 'http')) === 'https' ? 'https' : 'http';
        $remoteAddr = method_exists($connection, 'getRemoteIp') ? (string) $connection->getRemoteIp() : '';

        $_SERVER = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $target,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTP_HOST' => $host,
            'REMOTE_ADDR' => $remoteAddr,
        ];
        $_COOKIE = $cookies;

        $sessionName = session_name();
        $receivedSession = is_string($sessionName) ? (string) ($cookies[$sessionName] ?? '') : '';
        $hadIncoming = $receivedSession !== '' && preg_match(self::SESSION_ID, $receivedSession) === 1;
        if ($hadIncoming) {
            session_id($receivedSession);
        }

        try {
            Session::enableLazyStart();
            $rawBody = method_exists($native, 'rawBody') ? (string) $native->rawBody() : '';
            $body = new StringStream($rawBody);
            $request = new Request($method, $scheme . '://' . $host . $target, $headers, $body, '1.1', $_SERVER);

            if ($cookies !== []) {
                $request = $request->withCookieParams($cookies);
            }
            if ($query !== []) {
                $request = $request->withQueryParams($query);
            }
            if ($post !== []) {
                $request = $request->withParsedBody($post);
            }
            if ($files !== []) {
                $request = $request->withUploadedFiles(self::normalizeFiles($files));
            }

            $response = $this->application->handle($request);

            $outHeaders = [];
            foreach ($response->getHeaders() as $name => $values) {
                $outHeaders[$name] = count($values) === 1 ? $values[0] : $values;
            }

            $sessionActive = session_status() === PHP_SESSION_ACTIVE;
            $sessionDestroyed = Session::wasDestroyed();
            if (($sessionActive || ($sessionDestroyed && $hadIncoming)) && is_string($sessionName)) {
                $sessionConfig = SessionConfig::from(Config::repository());
                $secure = $sessionConfig->secure ?? ($scheme === 'https');
                $sessionId = $sessionActive ? session_id() : '';

                if ($sessionActive && $sessionId !== '' && $sessionId !== $receivedSession) {
                    $cookieHeader = (new Cookie(
                        name: $sessionName,
                        value: $sessionId,
                        path: '/',
                        secure: $secure,
                        httpOnly: $sessionConfig->httpOnly,
                        sameSite: $sessionConfig->sameSite,
                    ))->toHeader();
                    $outHeaders = self::appendHeader($outHeaders, 'Set-Cookie', $cookieHeader);
                } elseif ($sessionDestroyed && $hadIncoming) {
                    $outHeaders = self::appendHeader(
                        $outHeaders,
                        'Set-Cookie',
                        Cookie::expiring($sessionName, '/', null, $secure)->toHeader(),
                    );
                }
            }

            $resBody = $response->getBody();
            if (!$resBody instanceof StringStream && $resBody->isSeekable()) {
                $resBody->rewind();
            }
            $payload = (string) $resBody;
            $resBody->close();

            $connection->send($this->createResponse($response->getStatusCode(), $outHeaders, $payload));
        } catch (Throwable $error) {
            error_log('NeoFramework Workerman request failed: ' . $error->getMessage());
            $connection->send($this->createResponse(
                500,
                ['Content-Type' => 'text/plain; charset=utf-8'],
                'Internal Server Error',
            ));
        } finally {
            Session::disableLazyStart();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
            }
            if ($hadIncoming || session_id() !== '') {
                session_id('');
            }
            $_SESSION = [];
            $_COOKIE = [];
            $_SERVER = [];

            $this->handled++;
            if ($this->gcEvery > 0 && ($this->handled % $this->gcEvery) === 0) {
                gc_collect_cycles();
            }
        }
    }

    /**
     * @param array<string,string|list<string>> $headers
     */
    private function createResponse(int $status, array $headers, string $body): object
    {
        $responseClass = 'Workerman\\Protocols\\Http\\Response';
        if (class_exists($responseClass)) {
            return new $responseClass($status, $headers, $body);
        }

        return (object) [
            'status' => $status,
            'headers' => $headers,
            'body' => $body,
        ];
    }

    /**
     * @param array<string,string|list<string>> $headers
     * @return array<string,string|list<string>>
     */
    private static function appendHeader(array $headers, string $name, string $value): array
    {
        if (!isset($headers[$name])) {
            $headers[$name] = $value;

            return $headers;
        }

        $existing = is_array($headers[$name]) ? $headers[$name] : [$headers[$name]];
        $existing[] = $value;
        $headers[$name] = $existing;

        return $headers;
    }

    /**
     * Converte o formato de arquivos do Workerman (`tmp_name`, `size`, `error`, `name`, `type`)
     * para instâncias PSR-7 `UploadedFile`.
     *
     * @param array<string,mixed> $files
     * @return array<string,mixed>
     */
    private static function normalizeFiles(array $files): array
    {
        $normalized = [];

        foreach ($files as $key => $spec) {
            if (!is_array($spec)) {
                continue;
            }
            if (isset($spec['tmp_name']) && is_string($spec['tmp_name'])) {
                $normalized[$key] = new UploadedFile(
                    $spec['tmp_name'],
                    isset($spec['size']) ? (int) $spec['size'] : null,
                    isset($spec['error']) ? (int) $spec['error'] : UPLOAD_ERR_OK,
                    isset($spec['name']) ? (string) $spec['name'] : null,
                    isset($spec['type']) ? (string) $spec['type'] : null,
                );
            } else {
                $normalized[$key] = self::normalizeFiles($spec);
            }
        }

        return $normalized;
    }
}
