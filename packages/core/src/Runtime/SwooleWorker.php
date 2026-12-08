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
 * Adapter reutilizável para rodar o NeoFramework sobre Swoole HTTP Server
 * em modo worker sequencial (sem interleaving de sessão/superglobais).
 */
final class SwooleWorker
{
    private ?string $sessionName = null;
    private ?ConfigRepositoryInterface $cachedConfigRepo = null;
    /** @var list<string> */
    private array $cachedTrustedProxies = [];

    public function __construct(private readonly Application $application)
    {
    }

    /**
     * Inicia o servidor HTTP Swoole.
     *
     * @param array<string,mixed> $settings Configurações extras repassadas ao Swoole\Http\Server::set()
     */
    public function serve(string $host = '0.0.0.0', int $port = 8082, array $settings = []): void
    {
        $serverClass = 'Swoole\\Http\\Server';
        if (!class_exists($serverClass)) {
            throw new \LogicException('A extensão Swoole não está carregada.');
        }

        $this->application->boot();
        $server = new $serverClass($host, $port);
        $server->set([
            'worker_num' => 1,
            'enable_coroutine' => false,
            'log_file' => '/dev/stderr',
            ...$settings,
        ]);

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
        $parsedHost = RuntimeHttp::parseHostHeader($rawHost, 'swoole');
        if ($parsedHost === null) {
            $out->status(400);
            $out->header('Content-Type', 'text/plain; charset=utf-8');
            $out->end('Bad Request: Invalid Host header');

            return;
        }
        [$host, $port] = $parsedHost;

        $remoteAddr = (string) ($server['remote_addr'] ?? '');
        $trustedProxies = $this->trustedProxies();
        $forwardedProto = $trustedProxies !== [] && isset($headers['x-forwarded-proto'])
            ? (string) $headers['x-forwarded-proto']
            : null;
        $scheme = RuntimeHttp::resolveScheme($forwardedProto, $remoteAddr, $trustedProxies);

        $rawProtocol = (string) ($server['server_protocol'] ?? 'HTTP/1.1');
        $protocol = str_starts_with($rawProtocol, 'HTTP/') ? substr($rawProtocol, 5) : '1.1';

        $sessionName = $this->sessionName ??= (is_string($n = session_name()) ? $n : '');
        $receivedSession = '';
        $hadIncoming = false;
        $cookies = $native->cookie ?? null;
        if ($sessionName !== '' && is_array($cookies) && isset($cookies[$sessionName])) {
            $candidate = (string) $cookies[$sessionName];
            if ($candidate !== '' && preg_match(RuntimeHttp::SESSION_ID, $candidate) === 1) {
                $receivedSession = $candidate;
                $hadIncoming = true;
                $_COOKIE = [$sessionName => $receivedSession];
                session_id($receivedSession);
            }
        }

        try {
            Session::enableLazyStart();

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
            );

            $response = $this->application->handle($request);

            $out->status($response->getStatusCode());
            /** @var list<string> $setCookies */
            $setCookies = [];
            foreach ($response->getHeaders() as $name => $values) {
                if (strtolower($name) === 'set-cookie') {
                    foreach ($values as $cookieVal) {
                        $setCookies[] = $cookieVal;
                    }
                    continue;
                }
                $out->header($name, count($values) === 1 ? $values[0] : implode(', ', $values));
            }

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

            if ($setCookies !== []) {
                $out->header('Set-Cookie', count($setCookies) === 1 ? $setCookies[0] : $setCookies);
            }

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
            $out->end($payload);
        } catch (Throwable $error) {
            error_log('NeoFramework Swoole request failed: ' . $error->getMessage());
            $out->status(500);
            $out->header('Content-Type', 'text/plain; charset=utf-8');
            $out->end('Internal Server Error');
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
}
