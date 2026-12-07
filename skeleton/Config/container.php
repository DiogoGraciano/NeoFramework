<?php
declare(strict_types=1);

/*
 * Definições do container pertencentes à aplicação.
 *
 * Exemplo para autenticação:
 *
 * return [
 *     \NeoFramework\Core\Auth\UserProviderInterface::class => \DI\autowire(\App\Auth\UserProvider::class),
 *     \NeoFramework\Core\Auth\TokenRepositoryInterface::class => \DI\autowire(\App\Auth\DatabaseTokenRepository::class),
 * ];
 */
return [];
