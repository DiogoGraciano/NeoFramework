<?php

declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use NeoFramework\Core\Application;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Config\HttpConfig;
use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Http\Cookie;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\StringStream;
use NeoFramework\Core\Response;
use NeoFramework\Core\Session;
use NeoFramework\Core\Session\FileSessionStore;
use NeoFramework\Core\Session\ScopedSessionState;
use NeoFramework\Core\Session\SessionStoreInterface;
use Throwable;

/**
 * Adapter reutilizável para rodar o NeoFramework sobre Swoole HTTP Server.
 *
 * Suporta dois modos:
 * - **Sequencial (`enable_coroutine => false`, padrão):** máximo desempenho em
 *   cargas CPU-bound/banco local e 100% compatível com código PHP legado.
 * - **Corrotinas (`enable_coroutine => true`, opt-in):** isola controllers por
 *   `clone`, usa `SessionStoreInterface` no `RequestScope` (sem `$_SESSION` nem
 *   `$_COOKIE`), registra `CoroutinePdoPool` na NeoORM e fixa `c_stack_size` em
 *   512 KiB para evitar contenção de `mmap` no Alpine/musl.
 */
final class SwooleWorker
{
    private const DEFAULT_COROUTINE_C_STACK_SIZE = 512 * 1024;

    private ?string $sessionName = null;
    private bool $persistentLazySession = false;
    private bool $coroutineSessionMode;
    private ?ConfigRepositoryInterface $cachedConfigRepo = null;
    /** @var list<string> */
    private array $cachedTrustedProxies = [];

    private ?string $lastRawHost = null;
    private string $lastHost = 'swoole';
    private ?int $lastPort = null;

    public function __construct(
        private readonly Application $application,
        private ?SessionStoreInterface $sessionStore = null,
        private readonly int $dbPoolSize = 16,
        private readonly int $sessionTtlSeconds = 7200,
    ) {
        if ($dbPoolSize < 1) {
            throw new \InvalidArgumentException('dbPoolSize must be at least 1.');
        }
        if ($sessionTtlSeconds < 1) {
            throw new \InvalidArgumentException('sessionTtlSeconds must be at least 1.');
        }

        $this->coroutineSessionMode = $sessionStore !== null;
    }

    /**
     * Inicia o servidor HTTP Swoole.
     *
     * Por padrão usa `SWOOLE_BASE` (sem salto de IPC entre reactor e worker) e
     * ativa `enable_reuse_port` quando há múltiplos workers. O boot da aplicação
     * acontece em `workerStart` para que cada processo filho mantenha conexões
     * de banco e caches próprios.
     *
     * @param array<string,mixed> $settings Configurações extras repassadas ao Swoole\Http\Server::set()
     */
    public function serve(string $host = '0.0.0.0', int $port = 8082, array $settings = [], ?int $mode = null): void
    {
        $serverClass = 'Swoole\\Http\\Server';
        if (!class_exists($serverClass)) {
            throw new \LogicException('A extensão Swoole não está carregada.');
        }

        $swooleBase = defined('SWOOLE_BASE') ? (int) constant('SWOOLE_BASE') : 1;
        $serverMode = $mode ?? $swooleBase;
        $workerNum = is_int($settings['worker_num'] ?? null) ? $settings['worker_num'] : 1;
        $enableCoroutine = (bool) ($settings['enable_coroutine'] ?? false);

        $cStackSize = is_int($settings['c_stack_size'] ?? null)
            ? $settings['c_stack_size']
            : self::DEFAULT_COROUTINE_C_STACK_SIZE;
        unset($settings['c_stack_size']);

        if ($enableCoroutine) {
            $this->configureSwooleCoroutines($cStackSize, $settings['hook_flags'] ?? null);
            $this->coroutineSessionMode = true;
            $this->sessionStore ??= new FileSessionStore();
        }

        $server = new $serverClass($host, $port, $serverMode);
        $mergedSettings = [
            'worker_num' => 1,
            'enable_coroutine' => false,
            'log_file' => '/dev/stderr',
            ...$settings,
        ];
        if ($enableCoroutine && !array_key_exists('hook_flags', $mergedSettings) && defined('SWOOLE_HOOK_ALL')) {
            $mergedSettings['hook_flags'] = constant('SWOOLE_HOOK_ALL');
        }
        if ($serverMode === $swooleBase && $workerNum > 1 && !array_key_exists('enable_reuse_port', $mergedSettings)) {
            $mergedSettings['enable_reuse_port'] = true;
        }
        $server->set($mergedSettings);

        $this->persistentLazySession = !$enableCoroutine;

        $server->on('workerStart', function () use ($enableCoroutine, $cStackSize, $mergedSettings): void {
            if ($enableCoroutine) {
                $this->configureSwooleCoroutines($cStackSize, $mergedSettings['hook_flags'] ?? null);
                RequestScopeContext::setCoroutineAware(true);
            } else {
                RequestScopeContext::setCoroutineAware(false);
                Session::enableLazyStart();
            }

            $this->application->boot();

            if ($enableCoroutine) {
                $this->configureOrmPool();
            }

            $this->sessionName = is_string($n = session_name()) ? $n : '';
            $this->trustedProxies();
        });

        $server->on('request', function (object $native, object $out): void {
            $this->handleNative($native, $out);
        });

        $server->start();
    }

    /**
     * Processa uma requisição nativa Swoole (útil também em testes sem subir socket).
     */
    public function handleNative(object $native, object $out): void
    {
        $server = is_array($native->server ?? null) ? $native->server : [];
        $headers = is_array($native->header ?? null) ? $native->header : [];

        $method = (string) ($server['request_method'] ?? 'GET');
        $path = (string) ($server['request_uri'] ?? '/');
        if ($path === '') {
            $path = '/';
        }
        $query = (string) ($server['query_string'] ?? '');
        $target = $query !== '' ? $path . '?' . $query : $path;

        $rawHost = isset($headers['host']) ? (string) $headers['host'] : 'swoole';
        if ($rawHost === $this->lastRawHost) {
            $host = $this->lastHost;
            $port = $this->lastPort;
        } else {
            $parsedHost = RuntimeHttp::parseHostHeader($rawHost, 'swoole');
            if ($parsedHost === null) {
                $out->status(400);
                $out->header('Content-Type', 'text/plain; charset=utf-8');
                $out->end('Bad Request: Invalid Host header');

                return;
            }
            [$host, $port] = $parsedHost;
            $this->lastRawHost = $rawHost;
            $this->lastHost = $host;
            $this->lastPort = $port;
        }

        $remoteAddr = (string) ($server['remote_addr'] ?? '');
        $trustedProxies = $this->trustedProxies();
        $scheme = ($trustedProxies !== [] && isset($headers['x-forwarded-proto']))
            ? RuntimeHttp::resolveScheme((string) $headers['x-forwarded-proto'], $remoteAddr, $trustedProxies)
            : 'http';

        $rawProtocol = (string) ($server['server_protocol'] ?? 'HTTP/1.1');
        $protocol = $rawProtocol === 'HTTP/1.1'
            ? '1.1'
            : (str_starts_with($rawProtocol, 'HTTP/') ? substr($rawProtocol, 5) : '1.1');

        $sessionName = $this->sessionName ??= (is_string($n = session_name()) ? $n : '');
        $receivedSession = '';
        $hadIncoming = false;
        $cookies = $native->cookie ?? null;
        if ($sessionName !== '' && is_array($cookies) && isset($cookies[$sessionName])) {
            $candidate = (string) $cookies[$sessionName];
            if ($candidate !== '' && preg_match(RuntimeHttp::SESSION_ID, $candidate) === 1) {
                $receivedSession = $candidate;
                $hadIncoming = true;
            }
        }

        if ($this->coroutineSessionMode) {
            $this->handleCoroutineRequest(
                $native,
                $out,
                $headers,
                $method,
                $scheme,
                $host,
                $port,
                $path,
                $query,
                $target,
                $remoteAddr,
                $protocol,
                $sessionName,
                $receivedSession,
                $hadIncoming,
            );

            return;
        }

        if ($hadIncoming) {
            $_COOKIE = [$sessionName => $receivedSession];
            session_id($receivedSession);
        }

        try {
            if (!$this->persistentLazySession) {
                Session::enableLazyStart();
            }

            $request = new SwooleServerRequest(
                $native,
                $headers,
                $method,
                $scheme,
                $host,
                $port,
                $path,
                $query,
                $target,
                $remoteAddr,
                $protocol,
                true,
            );

            $response = $this->application->handle($request);

            $out->status($response->getStatusCode());
            /** @var list<string> $setCookies */
            $setCookies = [];
            $hasSetCookie = !$response instanceof Response || $response->hasHeader('set-cookie');
            if (!$hasSetCookie) {
                foreach ($response->getHeaders() as $name => $values) {
                    $out->header($name, count($values) === 1 ? $values[0] : implode(', ', $values));
                }
            } else {
                foreach ($response->getHeaders() as $name => $values) {
                    if (strtolower($name) === 'set-cookie') {
                        foreach ($values as $cookieVal) {
                            $setCookies[] = $cookieVal;
                        }
                        continue;
                    }
                    $out->header($name, count($values) === 1 ? $values[0] : implode(', ', $values));
                }
            }

            if ($hadIncoming || Session::hasActivity() || session_status() === PHP_SESSION_ACTIVE) {
                $sessionActive = session_status() === PHP_SESSION_ACTIVE;
                $sessionDestroyed = Session::wasDestroyed();
                if (($sessionActive || ($sessionDestroyed && $hadIncoming)) && $sessionName !== '') {
                    $sessionConfig = SessionConfig::from(Config::repository());
                    $secure = $sessionConfig->secure ?? ($scheme === 'https');
                    $sessionId = $sessionActive ? session_id() : '';

                    if ($sessionActive && $sessionId !== '' && $sessionId !== $receivedSession) {
                        $setCookies[] = (new Cookie(
                            name: $sessionName,
                            value: $sessionId,
                            path: '/',
                            secure: $secure,
                            httpOnly: $sessionConfig->httpOnly,
                            sameSite: $sessionConfig->sameSite,
                        ))->toHeader();
                    } elseif ($sessionDestroyed && $hadIncoming) {
                        $setCookies[] = Cookie::expiring($sessionName, '/', null, $secure)->toHeader();
                    }
                }
            }

            if ($setCookies !== []) {
                $out->header('Set-Cookie', count($setCookies) === 1 ? $setCookies[0] : $setCookies);
            }

            $payload = $response instanceof Response ? $response->rawBodyString() : null;
            if ($payload === null) {
                $body = $response->getBody();
                if ($body instanceof StringStream) {
                    $payload = (string) $body;
                } else {
                    if ($body->isSeekable()) {
                        $body->rewind();
                    }
                    $payload = (string) $body;
                    $body->close();
                }
            }
            $out->end($payload);
        } catch (Throwable $error) {
            error_log('NeoFramework Swoole request failed: ' . $error->getMessage());
            $out->status(500);
            $out->header('Content-Type', 'text/plain; charset=utf-8');
            $out->end('Internal Server Error');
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
        }
    }

    /**
     * Atende a requisição em modo coroutine-safe: nenhuma superglobal (`$_SESSION`,
     * `$_COOKIE`) nem `session_start()` são tocados; toda sessão vive no
     * `ScopedSessionState` anexado ao `RequestScope` da corrotina corrente.
     *
     * @param array<string,mixed> $headers
     */
    private function handleCoroutineRequest(
        object $native,
        object $out,
        array $headers,
        string $method,
        string $scheme,
        string $host,
        ?int $port,
        string $path,
        string $query,
        string $target,
        string $remoteAddr,
        string $protocol,
        string $sessionName,
        string $receivedSession,
        bool $hadIncoming,
    ): void {
        $store = $this->sessionStore ??= new FileSessionStore();
        $sessionState = new ScopedSessionState($store, $hadIncoming ? $receivedSession : null, $this->sessionTtlSeconds);

        try {
            $request = (new SwooleServerRequest(
                $native,
                $headers,
                $method,
                $scheme,
                $host,
                $port,
                $path,
                $query,
                $target,
                $remoteAddr,
                $protocol,
                true,
            ))->attachInitialAttribute(RequestAttributes::SESSION_STATE, $sessionState, true);

            $response = $this->application->handle($request);

            $out->status($response->getStatusCode());
            /** @var list<string> $setCookies */
            $setCookies = [];
            $hasSetCookie = !$response instanceof Response || $response->hasHeader('set-cookie');
            if (!$hasSetCookie) {
                foreach ($response->getHeaders() as $name => $values) {
                    $out->header($name, count($values) === 1 ? $values[0] : implode(', ', $values));
                }
            } else {
                foreach ($response->getHeaders() as $name => $values) {
                    if (strtolower($name) === 'set-cookie') {
                        foreach ($values as $cookieVal) {
                            $setCookies[] = $cookieVal;
                        }
                        continue;
                    }
                    $out->header($name, count($values) === 1 ? $values[0] : implode(', ', $values));
                }
            }

            if ($sessionName !== '' && ($sessionState->started || ($sessionState->destroyed && $hadIncoming))) {
                $sessionConfig = SessionConfig::from(Config::repository());
                $secure = $sessionConfig->secure ?? ($scheme === 'https');

                if ($sessionState->started && $sessionState->id !== null && $sessionState->id !== $receivedSession) {
                    $setCookies[] = (new Cookie(
                        name: $sessionName,
                        value: $sessionState->id,
                        path: '/',
                        secure: $secure,
                        httpOnly: $sessionConfig->httpOnly,
                        sameSite: $sessionConfig->sameSite,
                    ))->toHeader();
                } elseif ($sessionState->destroyed && $hadIncoming) {
                    $setCookies[] = Cookie::expiring($sessionName, '/', null, $secure)->toHeader();
                }
            }

            if ($setCookies !== []) {
                $out->header('Set-Cookie', count($setCookies) === 1 ? $setCookies[0] : $setCookies);
            }

            $payload = $response instanceof Response ? $response->rawBodyString() : null;
            if ($payload === null) {
                $body = $response->getBody();
                if ($body instanceof StringStream) {
                    $payload = (string) $body;
                } else {
                    if ($body->isSeekable()) {
                        $body->rewind();
                    }
                    $payload = (string) $body;
                    $body->close();
                }
            }
            $out->end($payload);
        } catch (Throwable $error) {
            error_log('NeoFramework Swoole request failed: ' . $error->getMessage());
            $out->status(500);
            $out->header('Content-Type', 'text/plain; charset=utf-8');
            $out->end('Internal Server Error');
        }
    }

    private function configureSwooleCoroutines(int $cStackSize, mixed $hookFlags): void
    {
        $coroutineClass = 'Swoole\\Coroutine';
        if (!class_exists($coroutineClass)) {
            return;
        }

        $options = ['c_stack_size' => $cStackSize];
        if (is_int($hookFlags)) {
            $options['hook_flags'] = $hookFlags;
        } elseif (defined('SWOOLE_HOOK_ALL')) {
            $options['hook_flags'] = constant('SWOOLE_HOOK_ALL');
        }

        $coroutineClass::set($options);
    }

    private function configureOrmPool(): void
    {
        if (!class_exists(\Diogodg\Neoorm\Connection::class) || !class_exists(\Diogodg\Neoorm\CoroutinePdoPool::class)) {
            return;
        }

        $pool = new \Diogodg\Neoorm\CoroutinePdoPool(
            static fn (): \PDO => \Diogodg\Neoorm\DatabaseConfig::fromConfig()->connect(),
            $this->dbPoolSize,
        );

        \Diogodg\Neoorm\Connection::usePool(
            $pool,
            static fn (): ?int => RequestScopeContext::currentCoroutineId(),
        );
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
}
