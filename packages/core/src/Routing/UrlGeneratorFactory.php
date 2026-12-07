<?php

declare(strict_types=1);

namespace NeoFramework\Core\Routing;

use NeoFramework\Core\Config;
use NeoFramework\Core\Config\AppConfig;
use NeoFramework\Core\Config\CryptoConfig;
use NeoFramework\Core\Http\BasePath;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\RouteCache;
use Psr\Http\Message\ServerRequestInterface;
use RuntimeException;

/** Monta os geradores de URL a partir da configuração e do mapa de rotas. */
final class UrlGeneratorFactory
{
    private function __construct()
    {
    }

    public static function make(): UrlGenerator
    {
        $request = RequestScopeContext::current()?->get(ServerRequestInterface::class);
        $server = $request instanceof ServerRequestInterface ? $request->getServerParams() : $_SERVER;

        return new UrlGenerator(
            RouteCache::get()['named'],
            BasePath::resolve($server),
            AppConfig::from(Config::repository())->url,
        );
    }

    /**
     * A chave de assinatura é a de autenticação do `crypto`, não a de
     * criptografia: são propósitos distintos, e reusar a mesma chave para
     * assinar e cifrar enfraquece as duas.
     */
    public static function signer(): SignedUrlGenerator
    {
        $crypto = CryptoConfig::from(Config::repository());
        if ($crypto->authenticationKey === '') throw new RuntimeException("Assinar URLs exige 'crypto.authentication_key' configurada.");

        return new SignedUrlGenerator(self::make(), $crypto->decodedAuthenticationKey());
    }
}
