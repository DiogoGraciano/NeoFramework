<?php
declare(strict_types=1);

namespace NeoFramework\Core\Runtime;

use NeoFramework\Core\Application;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Http\Cookie;
use NeoFramework\Core\Request;
use NeoFramework\Core\Session;
use Throwable;

/**
 * Adapter reutilizável para rodar o NeoFramework sobre Swoole HTTP Server
 * em modo worker sequencial (sem interleaving de sessão/superglobais).
 */
final readonly class SwooleWorker
{
    public function __construct(private Application $application)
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
        $cookies = is_array($native->cookie ?? null) ? $native->cookie : [];
        $query = is_array($native->get ?? null) ? $native->get : [];
        $post = is_array($native->post ?? null) ? $native->post : null;

        $method = (string) ($server['request_method'] ?? 'GET');
        $target = (string) ($server['request_uri'] ?? '/');
        if (($server['query_string'] ?? '') !== '') {
            $target .= '?' . $server['query_string'];
        }
        $host = (string) ($headers['host'] ?? 'swoole');
        $scheme = strtolower((string) ($headers['x-forwarded-proto'] ?? 'http')) === 'https' ? 'https' : 'http';
        $remoteAddr = (string) ($server['remote_addr'] ?? '');

        $_SERVER = [
            'REQUEST_METHOD' => $method,
            'REQUEST_URI' => $target,
            'SERVER_PROTOCOL' => 'HTTP/1.1',
            'HTTP_HOST' => $host,
            'REMOTE_ADDR' => $remoteAddr,
        ];
        $_COOKIE = $cookies;

        $sessionName = session_name();
        $receivedSession = (string) ($cookies[$sessionName] ?? '');
        $hadIncoming = $receivedSession !== '' && preg_match('/^[A-Za-z0-9,-]{22,256}$/', $receivedSession) === 1;
        if ($hadIncoming) {
            session_id($receivedSession);
        }

        try {
            Session::enableLazyStart();
            $rawBody = method_exists($native, 'rawContent') ? (string) ($native->rawContent() ?: '') : '';
            $request = (new Request($method, $scheme . '://' . $host . $target, $headers, $rawBody, '1.1', $_SERVER))
                ->withCookieParams($cookies)
                ->withQueryParams($query)
                ->withParsedBody($post);

            $response = $this->application->handle($request);

            $out->status($response->getStatusCode());
            foreach ($response->getHeaders() as $name => $values) {
                $out->header($name, implode(', ', $values));
            }

            $sessionActive = session_status() === PHP_SESSION_ACTIVE;
            $sessionDestroyed = Session::wasDestroyed();
            if ($sessionActive || ($sessionDestroyed && $hadIncoming)) {
                $sessionConfig = SessionConfig::from(Config::repository());
                $secure = $sessionConfig->secure ?? ($scheme === 'https');
                $sessionId = $sessionActive ? session_id() : '';

                if ($sessionActive && $sessionId !== '' && $sessionId !== $receivedSession) {
                    $cookie = new Cookie(
                        name: $sessionName,
                        value: $sessionId,
                        path: '/',
                        secure: $secure,
                        httpOnly: $sessionConfig->httpOnly,
                        sameSite: $sessionConfig->sameSite,
                    );
                    $out->header('Set-Cookie', $cookie->toHeader());
                } elseif ($sessionDestroyed && $hadIncoming) {
                    $out->header('Set-Cookie', Cookie::expiring($sessionName, '/', null, $secure)->toHeader());
                }
            }

            $body = $response->getBody();
            if ($body->isSeekable()) {
                $body->rewind();
            }
            $out->end((string) $body);
        } catch (Throwable $error) {
            error_log('NeoFramework Swoole request failed: ' . $error->getMessage());
            $out->status(500);
            $out->header('Content-Type', 'text/plain; charset=utf-8');
            $out->end('Internal Server Error');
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
        }
    }
}
