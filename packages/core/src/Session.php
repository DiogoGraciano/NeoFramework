<?php
declare(strict_types=1);

namespace NeoFramework\Core;

use NeoFramework\Core\Config\SessionConfig;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Session\ScopedSessionState;

final class Session
{
    private const CSRF_KEY = "CSRF_TOKEN";

    private static bool $lazyStart = false;
    private static bool $destroyed = false;
    private static bool $touched = false;

    /**
     * Habilita a inicialização sob demanda da sessão para a requisição HTTP atual.
     *
     * Rotas stateless (como APIs JSON) que nunca acessam `Session::*` evitam
     * abrir/gravar arquivo de sessão e emitir `Set-Cookie` a cada requisição.
     */
    public static function enableLazyStart(): void
    {
        self::$lazyStart = true;
        self::$destroyed = false;
        self::$touched = false;
    }

    public static function disableLazyStart(): void
    {
        self::$lazyStart = false;
        self::$destroyed = false;
        self::$touched = false;
    }

    public static function wasDestroyed(): bool
    {
        return self::$destroyed;
    }

    /** @internal */
    public static function hasActivity(): bool
    {
        return self::$touched || self::$destroyed;
    }

    /** @internal */
    public static function clearActivity(): void
    {
        self::$touched = false;
        self::$destroyed = false;
    }

    private static function hasIncomingCookie(): bool
    {
        $name = session_name();

        return is_string($name) && isset($_COOKIE[$name]) && $_COOKIE[$name] !== '';
    }

    private static function scopedState(): ?ScopedSessionState
    {
        $state = RequestScopeContext::current()?->get(ScopedSessionState::SCOPE_KEY);

        return $state instanceof ScopedSessionState ? $state : null;
    }

    private static function hydrateIfNeeded(bool $createIfMissing): void
    {
        $scoped = self::scopedState();
        if ($scoped !== null) {
            $data = $scoped->hydrate($createIfMissing);
            if ($data !== null) {
                $scope = RequestScopeContext::current();
                if ($scope !== null && !$scope->has('neoframework.session')) {
                    $scope->set('neoframework.session', $data);
                }
                self::ensureCsrfToken();
            }

            return;
        }

        if (!self::$lazyStart || session_status() !== PHP_SESSION_NONE) {
            return;
        }

        $scope = RequestScopeContext::current();
        if ($scope !== null && $scope->has('neoframework.session')) {
            return;
        }

        if (!$createIfMissing && !self::hasIncomingCookie()) {
            return;
        }

        self::start();
    }

    /**
     * @param int|string|null $cacheExpire Minutos. Aceita string por
     *        compatibilidade, mas session_cache_expire() exige int — sob
     *        strict_types a coerção silenciosa vira TypeError.
     */
    public static function start(int|string|null $cacheExpire = null, ?string $cacheLimiter = null):void
    {
        $scoped = self::scopedState();
        if ($scoped !== null) {
            $data = $scoped->hydrate(true);
            if ($data !== null) {
                $scope = RequestScopeContext::current();
                if ($scope !== null && !$scope->has('neoframework.session')) {
                    $scope->set('neoframework.session', $data);
                }
                self::ensureCsrfToken();
            }

            return;
        }

        if (session_status() === PHP_SESSION_NONE) {

            if ($cacheLimiter !== null) {
                session_cache_limiter($cacheLimiter);
            }

            if ($cacheExpire !== null) {
                session_cache_expire((int) $cacheExpire);
            }

            $config = SessionConfig::from(Config::repository());
            session_set_cookie_params(['httponly' => $config->httpOnly, 'secure' => $config->secure ?? Url::isSecure(), 'samesite' => $config->sameSite]);

            session_start();
            self::$touched = true;

            $scope = RequestScopeContext::current();
            if ($scope !== null && !$scope->has('neoframework.session')) {
                $scope->set('neoframework.session', is_array($_SESSION ?? null) ? $_SESSION : []);
            }

            self::ensureCsrfToken();
        }
    }

    /**
     * Gera o token CSRF apenas na primeira vez.
     *
     * Regenerar a cada requisição invalidaria todo formulário já renderizado,
     * tornando a validação impossível de passar.
     */
    private static function ensureCsrfToken():void
    {
        if (self::get(self::CSRF_KEY) === null) {
            self::set(self::CSRF_KEY, bin2hex(random_bytes(32)));
        }
    }

    /**
     * Força a criação de um token novo. Use após login/logout.
     */
    public static function regenerateCsrfToken():string
    {
        self::hydrateIfNeeded(true);
        $token = bin2hex(random_bytes(32));
        self::set(self::CSRF_KEY, $token);

        return $token;
    }

    public static function getCsrfToken():?string
    {
        self::hydrateIfNeeded(true);

        return self::get(self::CSRF_KEY);
    }

    /**
     * Compara em tempo constante o token recebido com o da sessão.
     */
    public static function validateCsrfToken(?string $token):bool
    {
        self::hydrateIfNeeded(false);
        $expected = self::get(self::CSRF_KEY);

        if (!is_string($expected) || $expected === "" || !is_string($token) || $token === "") {
            return false;
        }

        return hash_equals($expected, $token);
    }

    /**
     * Troca o identificador da sessão preservando os dados.
     *
     * Deve ser chamado sempre que o nível de privilégio mudar (login), para
     * impedir fixação de sessão.
     */
    public static function regenerateId(bool $deleteOldSession = true):bool
    {
        $scoped = self::scopedState();
        if ($scoped !== null) {
            self::hydrateIfNeeded(true);
            $scoped->regenerateId($deleteOldSession);

            return true;
        }

        self::hydrateIfNeeded(true);
        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        return session_regenerate_id($deleteOldSession);
    }

    public static function getId():string
    {
        $scoped = self::scopedState();
        if ($scoped !== null) {
            self::hydrateIfNeeded(true);

            return (string) ($scoped->id ?? '');
        }

        self::hydrateIfNeeded(true);

        return \session_id();
    }

    /**
     * Encerra a sessão: limpa os dados, expira o cookie e destrói o registro.
     */
    public static function destroy():bool
    {
        $scoped = self::scopedState();
        if ($scoped !== null) {
            $scope = RequestScopeContext::current();
            if ($scope !== null) {
                $scope->set('neoframework.session', []);
            }

            return $scoped->markDestroyed();
        }

        self::hydrateIfNeeded(false);
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $scope->set('neoframework.session', []);
        }

        if (session_status() !== PHP_SESSION_ACTIVE) {
            return false;
        }

        $_SESSION = [];

        if (ini_get("session.use_cookies")) {
            $params = session_get_cookie_params();
            setcookie(
                session_name(),
                '',
                [
                    'expires' => time() - 42000,
                    'path' => $params["path"],
                    'domain' => $params["domain"],
                    'secure' => $params["secure"],
                    'httponly' => $params["httponly"],
                    'samesite' => $params["samesite"],
                ]
            );
        }

        $destroyed = session_destroy();
        if ($destroyed) {
            self::$destroyed = true;
            self::$touched = true;
        }

        return $destroyed;
    }

    public static function set(string $nome, $valor):void
    {
        self::hydrateIfNeeded(true);
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $data = $scope->get('neoframework.session', []);
            if (!is_array($data)) {
                $data = [];
            }
            $data["neof_" . $nome] = $valor;
            $scope->set('neoframework.session', $data);
            $scoped = $scope->get(ScopedSessionState::SCOPE_KEY);
            if ($scoped instanceof ScopedSessionState) {
                $scoped->dirty = true;
            }
            return;
        }
        // O array é criado se ainda não existir: em CLI (jobs, comandos) não há
        // sessão ativa, e a versão anterior emitia warning ao escrever.
        if (!isset($_SESSION)) {
            $_SESSION = [];
        }

        $_SESSION["neof_" . $nome] = $valor;
    }

    public static function get(string $nome):mixed
    {
        self::hydrateIfNeeded(false);
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $data = $scope->get('neoframework.session', []);
            return is_array($data) ? ($data["neof_" . $nome] ?? null) : null;
        }
        if (!isset($_SESSION)) {
            return null;
        }

        return array_key_exists("neof_" . $nome, $_SESSION) ? $_SESSION["neof_" . $nome] : null;
    }

    public static function remove(string $nome): void
    {
        self::hydrateIfNeeded(false);
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $data = $scope->get('neoframework.session', []);
            if (is_array($data)) unset($data['neof_' . $nome]);
            $scope->set('neoframework.session', $data);
            $scoped = $scope->get(ScopedSessionState::SCOPE_KEY);
            if ($scoped instanceof ScopedSessionState && $scoped->started) {
                $scoped->dirty = true;
            }
            return;
        }
        unset($_SESSION['neof_' . $nome]);
    }

    /** Invalida todos os dados da sessão e troca seu identificador, se houver um. */
    public static function invalidate(): void
    {
        $scoped = self::scopedState();
        if ($scoped !== null) {
            self::hydrateIfNeeded(false);
            $scope = RequestScopeContext::current();
            if ($scope !== null) {
                $scope->set('neoframework.session', []);
            }
            if ($scoped->started || $scoped->incomingId !== null) {
                $scoped->regenerateId(true);
            }

            return;
        }

        self::hydrateIfNeeded(false);
        $scope = RequestScopeContext::current();
        if ($scope !== null) $scope->set('neoframework.session', []);
        if (session_status() === PHP_SESSION_ACTIVE) {
            $_SESSION = [];
            session_regenerate_id(true);
            return;
        }
        $_SESSION = [];
    }
}
