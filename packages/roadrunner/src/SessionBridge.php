<?php

declare(strict_types=1);

namespace NeoFramework\RoadRunner;

use NeoFramework\Core\Config;
use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Http\Cookie;
use NeoFramework\Core\Session;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Liga a sessão nativa do PHP ao ciclo PSR-7 do RoadRunner.
 *
 * Sob FPM e FrankenPHP o PHP recompõe `$_COOKIE` e coleta o `Set-Cookie` que
 * `session_start()` emite via `header()`. O RoadRunner não faz nem uma coisa nem
 * outra: ele entrega um request PSR-7 e monta a resposta a partir do objeto PSR-7,
 * ignorando `header()`. Sem esta ponte a sessão simplesmente não existia no
 * RoadRunner — nenhum cookie saía, e todo request começava do zero.
 */
final class SessionBridge
{
    /** O formato que o PHP gera. Aceitar id arbitrário do cliente é vetor de fixação. */
    private const ID = '/^[A-Za-z0-9,-]{22,256}$/D';

    private bool $hadIncomingId = false;
    private bool $isHttps = false;
    private bool $strictModeConfigured = false;

    public function open(ServerRequestInterface $request): void
    {
        $cookies = [];
        foreach ($request->getCookieParams() as $name => $value) {
            if (is_string($name) && is_scalar($value)) $cookies[$name] = (string) $value;
        }

        $_COOKIE = $cookies;
        $this->isHttps = strtolower($request->getUri()->getScheme()) === 'https'
            || strtolower($request->getHeaderLine('X-Forwarded-Proto')) === 'https';

        if (!$this->strictModeConfigured) {
            @ini_set('session.use_strict_mode', '1');
            $this->strictModeConfigured = true;
        }

        $incoming = $cookies[session_name()] ?? null;
        $this->hadIncomingId = $incoming !== null && preg_match(self::ID, $incoming) === 1;
        if ($this->hadIncomingId) session_id((string) $incoming);

        Session::enableLazyStart();
    }

    public function close(ResponseInterface $response): ResponseInterface
    {
        $active = session_status() === PHP_SESSION_ACTIVE;
        $destroyed = Session::wasDestroyed();

        if (!$active && !($destroyed && $this->hadIncomingId)) {
            $this->cleanup();

            return $response;
        }

        $name = (string) session_name();
        $hadIncoming = $this->hadIncomingId;
        $isHttps = $this->isHttps;
        $config = SessionConfig::from(Config::repository());
        $secure = $config->secure ?? $isHttps;

        if (!$active) {
            $this->cleanup();

            // Se a sessão foi destruída (ex.: logout), envia cookie expirado ao cliente.
            if ($name !== '') {
                return $response->withAddedHeader('Set-Cookie', Cookie::expiring($name, '/', null, $secure)->toHeader());
            }

            return $response;
        }

        $id = session_id();
        $emit = !$hadIncoming || ($_COOKIE[$name] ?? null) !== $id;

        session_write_close();
        $this->cleanup();

        if (!$emit || $id === false || $id === '') return $response;

        $cookie = new Cookie(
            $name,
            $id,
            secure: $secure,
            httpOnly: $config->httpOnly,
            sameSite: $config->sameSite,
        );

        return $response->withAddedHeader('Set-Cookie', $cookie->toHeader());
    }

    /** Limpa todo estado global de sessão/cookies mesmo quando a sessão não chegou a ficar ativa. */
    public function cleanup(): void
    {
        Session::disableLazyStart();

        if (session_status() === PHP_SESSION_ACTIVE) {
            session_write_close();
        }

        // Zerar é o ponto crítico: sem isto o worker mantém o id do cliente
        // anterior e a próxima requisição, de outra pessoa, abre a sessão dele.
        $_SESSION = [];
        $_COOKIE = [];
        if ($this->hadIncomingId || session_id() !== '') {
            session_id('');
        }
        $this->hadIncomingId = false;
        $this->isHttps = false;
    }
}
