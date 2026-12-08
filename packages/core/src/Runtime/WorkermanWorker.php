<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use NeoFramework\Core\Application;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Config\HttpConfig;
use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Http\Cookie;
use NeoFramework\Core\Http\StringStream;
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
    private int $handled = 0;
    private ?string $sessionName = null;
    private ?bool $hasWorkermanResponse = null;
    private ?ConfigRepositoryInterface $cachedConfigRepo = null;
    /** @var list<string> */
    private array $cachedTrustedProxies = [];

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
        $parsedHost = RuntimeHttp::parseHostHeader($rawHost, '127.0.0.1');
        if ($parsedHost === null) {
            $connection->send($this->createResponse(
                400,
                ['Content-Type' => 'text/plain; charset=utf-8'],
                'Bad Request: Invalid Host header',
            ));

            return;
        }
        [$host, $port] = $parsedHost;

        $remoteAddr = method_exists($connection, 'getRemoteIp') ? (string) $connection->getRemoteIp() : '';
        $trustedProxies = $this->trustedProxies();
        $forwardedProto = $trustedProxies !== [] ? self::readHeader($native, 'x-forwarded-proto') : null;
        $scheme = RuntimeHttp::resolveScheme($forwardedProto, $remoteAddr, $trustedProxies);
        $protocol = method_exists($native, 'protocolVersion') ? (string) $native->protocolVersion() : '1.1';

        $sessionName = $this->sessionName ??= (is_string($n = session_name()) ? $n : '');
        $receivedSession = '';
        $hadIncoming = false;
        if ($sessionName !== '' && method_exists($native, 'cookie')) {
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
            );

            $response = $this->application->handle($request);

            $outHeaders = [];
            foreach ($response->getHeaders() as $name => $values) {
                $outHeaders[$name] = count($values) === 1 ? $values[0] : $values;
            }

            $sessionActive = session_status() === PHP_SESSION_ACTIVE;
            $sessionDestroyed = Session::wasDestroyed();
            if (($sessionActive || ($sessionDestroyed && $hadIncoming)) && $sessionName !== '') {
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
            if ($resBody instanceof StringStream) {
                $payload = (string) $resBody;
            } else {
                if ($resBody->isSeekable()) {
                    $resBody->rewind();
                }
                $payload = (string) $resBody;
                $resBody->close();
            }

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
