<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use NeoFramework\Core\Application;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Config\HttpConfig;
use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Http\Cookie;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\StringStream;
use NeoFramework\Core\Response;
use NeoFramework\Core\Session;
use Psr\Http\Message\ResponseInterface;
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
    private const HEAD_CACHE_MAX_ENTRIES = 256;
    private const HEAD_CACHE_MAX_BYTES = 2048;

    private int $handled = 0;
    private ?string $sessionName = null;
    private ?bool $hasWorkermanResponse = null;
    private bool $useDirectPsr7Request = false;
    private bool $persistentLazySession = false;
    private ?string $nativeRequestClass = null;
    private ?string $nativeConnectionClass = null;
    private ?ConfigRepositoryInterface $cachedConfigRepo = null;
    /** @var list<string> */
    private array $cachedTrustedProxies = [];

    private ?string $lastRawHost = null;
    private string $lastHost = '127.0.0.1';
    private ?int $lastPort = null;

    /**
     * Cache limitado (256 entradas, <= 2 KiB) de headers brutos já validados pela RFC 9112.
     *
     * @var array<string,array{
     *     0:string, 1:string, 2:string, 3:string, 4:string,
     *     5:string, 6:?int, 7:bool, 8:bool, 9:?string
     * }>
     */
    private array $headCache = [];

    public function __construct(
        private readonly Application $application,
        private readonly int $gcEvery = 25000,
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
     * de banco, cache e event loop sem compartilhar sockets entre processos.
     *
     * @param array<string,mixed> $options Propriedades extras atribuídas ao `Workerman\Worker` (ex.: `name`, `user`, `group`).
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
        $worker->name = 'NeoFramework';

        foreach ($options as $key => $value) {
            $worker->{$key} = $value;
        }

        $httpProtocolClass = 'Workerman\\Protocols\\Http';
        if (class_exists($httpProtocolClass)) {
            $httpProtocolClass::requestClass(WorkermanPsr7Request::class);
            $this->useDirectPsr7Request = true;
        }
        $this->persistentLazySession = true;

        $worker->onWorkerStart = function (): void {
            RequestScopeContext::setCoroutineAware(false);
            $this->application->boot();
            Session::enableLazyStart();
            $this->sessionName = is_string($n = session_name()) ? $n : '';
            $this->trustedProxies();
        };

        if ($this->useDirectPsr7Request) {
            $worker->onMessage = function (object $connection, object $native): void {
                if ($native instanceof WorkermanPsr7Request) {
                    $this->handleDirectPsr7($connection, $native, true);

                    return;
                }
                $this->handleNative($connection, $native);
            };
        } else {
            $worker->onMessage = function (object $connection, object $native): void {
                $this->handleNative($connection, $native);
            };
        }

        $workerClass::runAll();
    }

    /**
     * Processa uma requisição nativa Workerman (útil também em testes sem subir socket).
     */
    public function handleNative(object $connection, object $native): void
    {
        $nativeConnClass = $this->nativeConnectionClass ??= class_exists('Workerman\\Connection\\TcpConnection')
            ? 'Workerman\\Connection\\TcpConnection'
            : '';
        $isNativeConn = $nativeConnClass !== '' && $connection instanceof $nativeConnClass;

        if ($this->useDirectPsr7Request && $native instanceof WorkermanPsr7Request) {
            $this->handleDirectPsr7($connection, $native, $isNativeConn);

            return;
        }

        $nativeReqClass = $this->nativeRequestClass ??= class_exists('Workerman\\Protocols\\Http\\Request')
            ? 'Workerman\\Protocols\\Http\\Request'
            : '';
        $isNative = $nativeReqClass !== '' && $native instanceof $nativeReqClass;

        $rawHead = null;
        if ($isNative) {
            $method = (string) $native->method();
            $target = (string) $native->uri();
            if ($target === '') {
                $target = '/';
            }
            $path = (string) $native->path();
            $query = (string) $native->queryString();
            $protocol = (string) $native->protocolVersion();
            $rawHead = (string) $native->rawHead();
            $rawHost = self::extractRawHeader($rawHead, "\r\nhost:") ?? '127.0.0.1';
        } else {
            $method = method_exists($native, 'method') ? (string) $native->method() : 'GET';
            $target = method_exists($native, 'uri') ? (string) $native->uri() : '/';
            if ($target === '') {
                $target = '/';
            }

            if (method_exists($native, 'path') && method_exists($native, 'queryString')) {
                $path = (string) $native->path();
                $query = (string) $native->queryString();
            } else {
                $qPos = strpos($target, '?');
                if ($qPos === false) {
                    $path = $target;
                    $query = '';
                } else {
                    $path = substr($target, 0, $qPos);
                    $query = substr($target, $qPos + 1);
                }
            }

            $rawHost = method_exists($native, 'host')
                ? (string) $native->host()
                : (self::readHeader($native, 'host') ?? '127.0.0.1');
            $protocol = method_exists($native, 'protocolVersion') ? (string) $native->protocolVersion() : '1.1';
        }

        if ($rawHost === $this->lastRawHost) {
            $host = $this->lastHost;
            $port = $this->lastPort;
        } else {
            $parsedHost = RuntimeHttp::parseHostHeader($rawHost, '127.0.0.1');
            if ($parsedHost === null) {
                if ($isNativeConn) {
                    $connection->send("HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Length: 31\r\n\r\nBad Request: Invalid Host header", true);
                    $connection->close();
                } else {
                    $connection->send($this->createResponse(
                        400,
                        ['Content-Type' => 'text/plain; charset=utf-8'],
                        'Bad Request: Invalid Host header',
                    ));
                }

                return;
            }
            [$host, $port] = $parsedHost;
            $this->lastRawHost = $rawHost;
            $this->lastHost = $host;
            $this->lastPort = $port;
        }

        $trustedProxies = $this->trustedProxies();
        if ($trustedProxies !== []) {
            $remoteAddr = ($isNativeConn || method_exists($connection, 'getRemoteIp')) ? (string) $connection->getRemoteIp() : '';
            $forwardedProto = $rawHead !== null
                ? self::extractRawHeader($rawHead, "\r\nx-forwarded-proto:")
                : self::readHeader($native, 'x-forwarded-proto');
            $scheme = RuntimeHttp::resolveScheme($forwardedProto, $remoteAddr, $trustedProxies);
        } else {
            $remoteAddr = '';
            $scheme = 'http';
        }

        $sessionName = $this->sessionName ??= (is_string($n = session_name()) ? $n : '');
        $receivedSession = '';
        $hadIncoming = false;
        if ($sessionName !== '' && ($rawHead !== null ? stripos($rawHead, "\r\ncookie:") !== false : method_exists($native, 'cookie'))) {
            $cookieVal = $native->cookie($sessionName);
            if (is_array($cookieVal)) {
                $cookieVal = $cookieVal[$sessionName] ?? null;
            }
            if (is_string($cookieVal) && $cookieVal !== '' && preg_match(RuntimeHttp::SESSION_ID, $cookieVal) === 1) {
                $receivedSession = $cookieVal;
                $hadIncoming = true;
                $_COOKIE = [$sessionName => $receivedSession];
                session_id($receivedSession);
            }
        }

        try {
            Session::enableLazyStart();

            $request = new WorkermanServerRequest(
                $native,
                $method,
                $scheme,
                $host,
                $port,
                $path === '' ? '/' : $path,
                $query,
                $target,
                $remoteAddr,
                $protocol,
                $isNative,
                $connection,
                true,
            );

            $response = $this->application->handle($request);

            $sessionCookieHeader = null;
            $sessionActive = session_status() === PHP_SESSION_ACTIVE;
            $sessionDestroyed = Session::wasDestroyed();
            if (($sessionActive || ($sessionDestroyed && $hadIncoming)) && $sessionName !== '') {
                $sessionConfig = SessionConfig::from(Config::repository());
                $secure = $sessionConfig->secure ?? ($scheme === 'https');
                $sessionId = $sessionActive ? session_id() : '';

                if ($sessionActive && $sessionId !== '' && $sessionId !== $receivedSession) {
                    $sessionCookieHeader = (new Cookie(
                        name: $sessionName,
                        value: $sessionId,
                        path: '/',
                        secure: $secure,
                        httpOnly: $sessionConfig->httpOnly,
                        sameSite: $sessionConfig->sameSite,
                    ))->toHeader();
                } elseif ($sessionDestroyed && $hadIncoming) {
                    $sessionCookieHeader = Cookie::expiring($sessionName, '/', null, $secure)->toHeader();
                }
            }

            $payload = $response instanceof Response ? $response->rawBodyString() : null;
            if ($payload === null) {
                $resBody = $response->getBody();
                if ($resBody instanceof StringStream) {
                    $payload = (string) $resBody;
                } else {
                    if ($resBody->isSeekable()) {
                        $resBody->rewind();
                    }
                    $payload = (string) $resBody;
                    $resBody->close();
                }
            }

            if ($isNativeConn) {
                $this->sendRawResponse($connection, $response, $payload, $sessionCookieHeader, $protocol, $rawHead);
            } else {
                $outHeaders = [];
                foreach ($response->getHeaders() as $name => $values) {
                    $outHeaders[$name] = count($values) === 1 ? $values[0] : $values;
                }
                if ($sessionCookieHeader !== null) {
                    $outHeaders = self::appendHeader($outHeaders, 'Set-Cookie', $sessionCookieHeader);
                }
                $connection->send($this->createResponse($response->getStatusCode(), $outHeaders, $payload));
            }
        } catch (Throwable $error) {
            error_log('NeoFramework Workerman request failed: ' . $error->getMessage());
            if ($isNativeConn) {
                $connection->send("HTTP/1.1 500 Internal Server Error\r\nConnection: keep-alive\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Length: 21\r\n\r\nInternal Server Error", true);
            } else {
                $connection->send($this->createResponse(
                    500,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Internal Server Error',
                ));
            }
        } finally {
            Session::disableLazyStart();
            if (session_status() === PHP_SESSION_ACTIVE) {
                session_write_close();
                $_SESSION = [];
                session_id('');
            } elseif ($hadIncoming) {
                session_id('');
            }
            if ($hadIncoming) {
                $_COOKIE = [];
            }

            $this->handled++;
            if ($this->gcEvery > 0 && ($this->handled % $this->gcEvery) === 0) {
                gc_collect_cycles();
            }
        }
    }

    /**
     * Caminho direto quando `Workerman\Protocols\Http::decode()` já instancia
     * `WorkermanPsr7Request` (1 único objeto PSR-7 por requisição, sem wrapper).
     */
    private function handleDirectPsr7(object $connection, WorkermanPsr7Request $request, bool $isNativeConn): void
    {
        $rawHead = $request->rawHeadSlice();
        $cached = $this->headCache[$rawHead] ?? null;
        if ($cached !== null) {
            [$method, $target, $path, $query, $protocol, $host, $port, $hasCookie, $close, $forwardedProto] = $cached;
            $trustedProxies = $this->trustedProxies();
            if ($trustedProxies !== []) {
                $remoteAddr = ($isNativeConn || method_exists($connection, 'getRemoteIp')) ? (string) $connection->getRemoteIp() : '';
                $scheme = RuntimeHttp::resolveScheme($forwardedProto, $remoteAddr, $trustedProxies);
            } else {
                $remoteAddr = '';
                $scheme = 'http';
            }
            $request->hydrateFastContext($method, $target, $path, $query, $protocol, $scheme, $host, $port, $remoteAddr);
        } else {
            $rawHead = $request->parseFastLine();
            $rawHost = self::extractRawHeader($rawHead, "\r\nhost:") ?? '127.0.0.1';

            if ($rawHost === $this->lastRawHost) {
                $host = $this->lastHost;
                $port = $this->lastPort;
            } else {
                $parsedHost = RuntimeHttp::parseHostHeader($rawHost, '127.0.0.1');
                if ($parsedHost === null) {
                    if ($isNativeConn) {
                        $connection->send("HTTP/1.1 400 Bad Request\r\nConnection: close\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Length: 31\r\n\r\nBad Request: Invalid Host header", true);
                        $connection->close();
                    } else {
                        $connection->send($this->createResponse(
                            400,
                            ['Content-Type' => 'text/plain; charset=utf-8'],
                            'Bad Request: Invalid Host header',
                        ));
                    }

                    return;
                }
                [$host, $port] = $parsedHost;
                $this->lastRawHost = $rawHost;
                $this->lastHost = $host;
                $this->lastPort = $port;
            }

            $protocol = $request->getProtocolVersion();
            $hasCookie = stripos($rawHead, "\r\ncookie:") !== false;
            $close = self::shouldCloseConnection($protocol, $rawHead);
            $forwardedProto = self::extractRawHeader($rawHead, "\r\nx-forwarded-proto:");

            if (strlen($rawHead) <= self::HEAD_CACHE_MAX_BYTES) {
                if (count($this->headCache) >= self::HEAD_CACHE_MAX_ENTRIES) {
                    unset($this->headCache[array_key_first($this->headCache)]);
                }
                $this->headCache[$rawHead] = [
                    $request->getMethod(),
                    $request->rawTarget(),
                    $request->rawPath(),
                    $request->rawQuery(),
                    $protocol,
                    $host,
                    $port,
                    $hasCookie,
                    $close,
                    $forwardedProto,
                ];
            }

            $trustedProxies = $this->trustedProxies();
            if ($trustedProxies !== []) {
                $remoteAddr = ($isNativeConn || method_exists($connection, 'getRemoteIp')) ? (string) $connection->getRemoteIp() : '';
                $scheme = RuntimeHttp::resolveScheme($forwardedProto, $remoteAddr, $trustedProxies);
            } else {
                $remoteAddr = '';
                $scheme = 'http';
            }

            $request->configureRuntimeContext($scheme, $host, $port, $remoteAddr);
        }

        $sessionName = $this->sessionName ??= (is_string($n = session_name()) ? $n : '');
        $receivedSession = '';
        $hadIncoming = false;
        if ($hasCookie && $sessionName !== '') {
            $cookieVal = $request->cookie($sessionName);
            if (is_array($cookieVal)) {
                $cookieVal = $cookieVal[$sessionName] ?? null;
            }
            if (is_string($cookieVal) && $cookieVal !== '' && preg_match(RuntimeHttp::SESSION_ID, $cookieVal) === 1) {
                $receivedSession = $cookieVal;
                $hadIncoming = true;
                $_COOKIE = [$sessionName => $receivedSession];
                session_id($receivedSession);
            }
        }

        try {
            if (!$this->persistentLazySession) {
                Session::enableLazyStart();
            }

            $response = $this->application->handle($request);

            $sessionCookieHeader = null;
            if ($hadIncoming || Session::hasActivity() || session_status() === PHP_SESSION_ACTIVE) {
                $sessionActive = session_status() === PHP_SESSION_ACTIVE;
                $sessionDestroyed = Session::wasDestroyed();
                if (($sessionActive || ($sessionDestroyed && $hadIncoming)) && $sessionName !== '') {
                    $sessionConfig = SessionConfig::from(Config::repository());
                    $secure = $sessionConfig->secure ?? ($scheme === 'https');
                    $sessionId = $sessionActive ? session_id() : '';

                    if ($sessionActive && $sessionId !== '' && $sessionId !== $receivedSession) {
                        $sessionCookieHeader = (new Cookie(
                            name: $sessionName,
                            value: $sessionId,
                            path: '/',
                            secure: $secure,
                            httpOnly: $sessionConfig->httpOnly,
                            sameSite: $sessionConfig->sameSite,
                        ))->toHeader();
                    } elseif ($sessionDestroyed && $hadIncoming) {
                        $sessionCookieHeader = Cookie::expiring($sessionName, '/', null, $secure)->toHeader();
                    }
                }
            }

            $payload = $response instanceof Response ? $response->rawBodyString() : null;
            if ($payload === null) {
                $resBody = $response->getBody();
                if ($resBody instanceof StringStream) {
                    $payload = (string) $resBody;
                } else {
                    if ($resBody->isSeekable()) {
                        $resBody->rewind();
                    }
                    $payload = (string) $resBody;
                    $resBody->close();
                }
            }

            if ($isNativeConn) {
                if (!$close && $protocol !== '1.0' && $response instanceof Response) {
                    $wire = $response->toHttp11KeepAlive($payload, $sessionCookieHeader);
                    if ($wire !== null) {
                        $connection->send($wire, true);
                    } else {
                        $this->sendRawResponse($connection, $response, $payload, $sessionCookieHeader, $protocol, $rawHead, $close);
                    }
                } else {
                    $this->sendRawResponse($connection, $response, $payload, $sessionCookieHeader, $protocol, $rawHead, $close);
                }
            } else {
                $outHeaders = [];
                foreach ($response->getHeaders() as $name => $values) {
                    $outHeaders[$name] = count($values) === 1 ? $values[0] : $values;
                }
                if ($sessionCookieHeader !== null) {
                    $outHeaders = self::appendHeader($outHeaders, 'Set-Cookie', $sessionCookieHeader);
                }
                $connection->send($this->createResponse($response->getStatusCode(), $outHeaders, $payload));
            }
        } catch (Throwable $error) {
            error_log('NeoFramework Workerman request failed: ' . $error->getMessage());
            if ($isNativeConn) {
                $connection->send("HTTP/1.1 500 Internal Server Error\r\nConnection: keep-alive\r\nContent-Type: text/plain; charset=utf-8\r\nContent-Length: 21\r\n\r\nInternal Server Error", true);
            } else {
                $connection->send($this->createResponse(
                    500,
                    ['Content-Type' => 'text/plain; charset=utf-8'],
                    'Internal Server Error',
                ));
            }
        } finally {
            if (!$this->persistentLazySession) {
                Session::disableLazyStart();
            }
            if ($hadIncoming || Session::hasActivity() || session_status() === PHP_SESSION_ACTIVE) {
                if (session_status() === PHP_SESSION_ACTIVE) {
                    session_write_close();
                    $_SESSION = [];
                    session_id('');
                } elseif ($hadIncoming) {
                    session_id('');
                }
                if ($hadIncoming) {
                    $_COOKIE = [];
                }
                if ($this->persistentLazySession) {
                    Session::clearActivity();
                }
            }

            $this->handled++;
            if ($this->gcEvery > 0 && ($this->handled % $this->gcEvery) === 0) {
                gc_collect_cycles();
            }
        }
    }

    private static function shouldCloseConnection(string $protocol, ?string $rawHead): bool
    {
        $close = $protocol === '1.0';
        if ($rawHead !== null && ($close ? stripos($rawHead, "\r\nconnection:") !== false : stripos($rawHead, 'close') !== false)) {
            $connHdr = self::extractRawHeader($rawHead, "\r\nconnection:");
            if ($connHdr !== null) {
                $lowerConn = strtolower($connHdr);
                $close = str_contains($lowerConn, 'close')
                    ? true
                    : ($protocol === '1.0' ? !str_contains($lowerConn, 'keep-alive') : false);
            }
        }

        return $close;
    }

    /**
     * Emite a resposta HTTP diretamente no socket Workerman em modo raw, evitando
     * alocar `Workerman\Protocols\Http\Response` e re-iterar headers em `Http::encode()`.
     */
    private function sendRawResponse(
        object $connection,
        ResponseInterface $response,
        string $payload,
        ?string $sessionCookieHeader,
        string $protocol,
        ?string $rawHead,
        ?bool $knownClose = null,
    ): void {
        $close = $knownClose ?? self::shouldCloseConnection($protocol, $rawHead);

        if (!$close && $protocol !== '1.0' && $response instanceof Response) {
            $wire = $response->toHttp11KeepAlive($payload, $sessionCookieHeader);
            if ($wire !== null) {
                $connection->send($wire, true);

                return;
            }
        }

        $status = $response->getStatusCode();
        $reason = $response->getReasonPhrase();

        $headerLines = '';
        $hasContentLength = false;
        $hasConnection = false;
        $hasTransferEncoding = false;

        foreach ($response->getHeaders() as $name => $values) {
            $lower = strtolower($name);
            if ($lower === 'content-length') {
                $hasContentLength = true;
            } elseif ($lower === 'connection') {
                $hasConnection = true;
            } elseif ($lower === 'transfer-encoding') {
                $hasTransferEncoding = true;
            }

            foreach ($values as $value) {
                $headerLines .= $name . ': ' . $value . "\r\n";
            }
        }

        if ($sessionCookieHeader !== null) {
            $headerLines .= 'Set-Cookie: ' . $sessionCookieHeader . "\r\n";
        }

        if (!$hasConnection) {
            $headerLines .= $close ? "Connection: close\r\n" : "Connection: keep-alive\r\n";
        }

        $noBodyStatus = ($status >= 100 && $status < 200) || $status === 204 || $status === 304;
        if (!$hasContentLength && !$hasTransferEncoding && !$noBodyStatus) {
            $headerLines .= 'Content-Length: ' . strlen($payload) . "\r\n";
        }

        $wire = 'HTTP/' . ($protocol === '1.0' ? '1.0' : '1.1') . ' ' . $status
            . ($reason !== '' ? ' ' . $reason : '')
            . "\r\n" . $headerLines . "\r\n" . ($noBodyStatus ? '' : $payload);

        if ($close) {
            $connection->close($wire, true);
        } else {
            $connection->send($wire, true);
        }
    }

    /**
     * Extrai um único header direto do `rawHead()` sem disparar `Request::parseHeaders()`.
     */
    private static function extractRawHeader(string $rawHead, string $needle): ?string
    {
        $pos = stripos($rawHead, $needle);
        if ($pos === false) {
            return null;
        }

        $start = $pos + strlen($needle);
        $end = strpos($rawHead, "\r\n", $start);
        $raw = $end === false ? substr($rawHead, $start) : substr($rawHead, $start, $end - $start);

        return trim($raw, " \t");
    }

    /** @return list<string> */
    private function trustedProxies(): array
    {
        $repo = Config::repository();
        if ($this->cachedConfigRepo !== $repo) {
            $this->cachedTrustedProxies = HttpConfig::from($repo)->trustedProxies;
            $this->cachedConfigRepo = $repo;
        }

        return $this->cachedTrustedProxies;
    }

    private static function readHeader(object $native, string $lowerName): ?string
    {
        if (!method_exists($native, 'header')) {
            return null;
        }
        $val = $native->header($lowerName);
        if (is_string($val)) {
            return $val;
        }
        if (is_array($val)) {
            if ($val !== [] && array_is_list($val)) {
                return implode(', ', array_map('strval', $val));
            }
            foreach ($val as $k => $v) {
                if (is_string($k) && strtolower($k) === $lowerName) {
                    return is_string($v) ? $v : null;
                }
            }
        }

        return null;
    }

    /**
     * @param array<string,string|list<string>> $headers
     */
    private function createResponse(int $status, array $headers, string $body): object
    {
        $responseClass = 'Workerman\\Protocols\\Http\\Response';
        if ($this->hasWorkermanResponse === null) {
            $this->hasWorkermanResponse = class_exists($responseClass);
        }
        if ($this->hasWorkermanResponse && class_exists($responseClass)) {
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
        $lower = strtolower($name);
        $targetKey = $name;
        foreach (array_keys($headers) as $existingKey) {
            if (strtolower($existingKey) === $lower) {
                $targetKey = $existingKey;
                break;
            }
        }

        if (!isset($headers[$targetKey])) {
            $headers[$name] = $value;

            return $headers;
        }

        $existing = is_array($headers[$targetKey]) ? $headers[$targetKey] : [$headers[$targetKey]];
        $existing[] = $value;
        $headers[$targetKey] = $existing;

        return $headers;
    }
}
