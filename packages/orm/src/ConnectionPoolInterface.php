<?php

declare(strict_types=1);

namespace Diogodg\Neoorm;

use PDO;

/**
 * Contrato de pool de conexões PDO para runtimes concorrentes (ex.: Swoole corrotinas).
 */
interface ConnectionPoolInterface
{
    /**
     * Obtém uma conexão exclusiva para o contexto/corrotina atual.
     */
    public function acquire(): PDO;

    /**
     * Devolve a conexão ao pool (descartando-a se estiver quebrada).
     */
    public function release(PDO $pdo): void;

    /**
     * Encerra e descarta todas as conexões ociosas no pool.
     */
    public function closeAll(): void;
}
