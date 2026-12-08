<?php
declare(strict_types=1);

namespace NeoFramework\Core;

use NeoFramework\Core\Config\AppConfig;
use NeoFramework\Core\Config\HttpConfig;
use NeoFramework\Core\Http\RequestScopeContext;
use Psr\Http\Message\ServerRequestInterface;

final class Url
{
    private static function currentRequest(): ?ServerRequestInterface
    {
        $request = RequestScopeContext::current()?->get(ServerRequestInterface::class);

        return $request instanceof ServerRequestInterface ? $request : null;
    }

    /** @return array<string,mixed> */
    private static function serverParams(): array
    {
        $params = self::currentRequest()?->getServerParams() ?? [];

        return $params === [] ? $_SERVER : [...$_SERVER, ...$params];
    }

    public static function getUriPath(): string
    {
        $request = self::currentRequest();
        if ($request !== null) {
            return $request->getUri()->getPath() ?: '/';
        }

        $uri = $_SERVER['REQUEST_URI'] ?? '';

        return $uri ? strtok($uri, '?') : '/';
    }

    public static function getPathRouter(): string
    {
        if (substr_count(self::getUriPath(), '/') > 1) {
            $method = array_values(array_filter(explode('/', self::getUriPath())));
            if (array_key_exists(1, $method))
                return $method[1];
        }

        return "index";
    }

    public static function getUriQuery(): string
    {
        $request = self::currentRequest();
        if ($request !== null) {
            return $request->getUri()->getQuery();
        }

        return $_SERVER['QUERY_STRING'] ?? '';
    }

    public static function getUriQueryArray(): array
    {
        $result = [];
        $query = Url::getUriQuery();

        !$query ?: parse_str($query, $result);

        return $result ? $result : [];
    }

    public static function getControlerByUri(){

        $uri = self::getUriPath();

        if($uri == "/"){
            return "home";
        }

        if(substr_count($uri,'/') > 1){
            [$controller] = array_values(array_filter(explode('/',$uri)));
            return (($controller));
        }
        return ((ltrim($uri,"/")));
    }

    /**
     * Indica se a requisição chegou por HTTPS.
     *
     * Cabeçalhos X-Forwarded-* são controlados pelo cliente e só são levados em
     * conta quando o REMOTE_ADDR está declarado em TRUSTED_PROXIES.
     */
    public static function isSecure(): bool
    {
        $request = self::currentRequest();
        if ($request !== null && strtolower($request->getUri()->getScheme()) === 'https') {
            return true;
        }

        $server = self::serverParams();
        $https = $server['HTTPS'] ?? '';

        if (!empty($https) && strtolower((string) $https) !== 'off') {
            return true;
        }

        if (($server['SERVER_PORT'] ?? null) == 443) {
            return true;
        }

        if (self::isFromTrustedProxy()) {
            $proto = strtolower($request !== null
                ? $request->getHeaderLine('X-Forwarded-Proto')
                : (string) ($server['HTTP_X_FORWARDED_PROTO'] ?? ''));

            if ($proto === 'https') {
                return true;
            }

            $port = $request !== null
                ? $request->getHeaderLine('X-Forwarded-Port')
                : ($server['HTTP_X_FORWARDED_PORT'] ?? null);

            if ($port == 443) {
                return true;
            }
        }

        return false;
    }

    /**
     * Verifica se a requisição veio de um proxy declarado em TRUSTED_PROXIES.
     */
    public static function isFromTrustedProxy(): bool
    {
        $trusted = HttpConfig::from(Config::repository())->trustedProxies;

        if (!$trusted) {
            return false;
        }

        $remote = self::serverParams()['REMOTE_ADDR'] ?? '';

        return is_string($remote) && $remote !== '' && in_array($remote, $trusted, true);
    }

    /**
     * URL base da aplicação, sempre terminada em barra.
     *
     * O Host informado pelo cliente só é usado quando APP_URL não está definida
     * e o host consta em TRUSTED_HOSTS; caso contrário cai para SERVER_NAME.
     * Sem isso, um Host forjado contamina qualquer link gerado (redirects,
     * e-mails de recuperação de senha, cache).
     */
    public static function getUrlBase(): string
    {
        $appUrl = AppConfig::from(Config::repository())->url;

        if ($appUrl !== '') {
            return rtrim($appUrl, '/') . '/';
        }

        $protocol = self::isSecure() ? 'https' : 'http';

        return rtrim($protocol . "://" . self::resolveHost(), '/') . '/';
    }

    /**
     * Resolve o host da requisição respeitando a allowlist TRUSTED_HOSTS.
     */
    private static function resolveHost(): string
    {
        $request = self::currentRequest();
        $server = self::serverParams();
        $host = $request !== null
            ? $request->getHeaderLine('Host')
            : (string) ($server['HTTP_HOST'] ?? '');
        $trusted = HttpConfig::from(Config::repository())->trustedHosts;

        if ($host !== '' && self::isValidHost($host) && $trusted !== [] && in_array(strtolower($host), array_map('strtolower', $trusted), true)) {
            return $host;
        }

        $fallback = (string) ($server['SERVER_NAME'] ?? '');

        if ($fallback !== '' && self::isValidHost($fallback)) {
            return $fallback;
        }

        return $trusted[0] ?? 'localhost';
    }

    /**
     * Recusa hosts com caracteres que permitiriam injeção de cabeçalho ou path.
     */
    private static function isValidHost(string $host): bool
    {
        return (bool) preg_match('/^[a-zA-Z0-9\-._]+(:\d{1,5})?$/D', $host);
    }

    public static function getUrlCompleta()
    {
        return rtrim(self::getUrlBase(), "/") . self::getUriPath();
    }
}
