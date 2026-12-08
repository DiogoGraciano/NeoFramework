<?php

declare(strict_types=1);

namespace NeoFramework\Core\Session;

/**
 * Contrato de persistência de sessão isolado de `$_SESSION`/`session_start()`.
 *
 * Usado em runtimes concorrentes (ex.: Swoole com corrotinas) onde o estado
 * global do manipulador nativo de sessão do PHP vazaria entre requisições.
 */
interface SessionStoreInterface
{
    /**
     * Lê os dados armazenados para o identificador informado, ou `null` quando
     * inexistente ou expirado.
     *
     * @return array<string,mixed>|null
     */
    public function read(string $id): ?array;

    /**
     * Grava os dados da sessão com o TTL informado em segundos.
     *
     * @param array<string,mixed> $data
     */
    public function write(string $id, array $data, int $ttlSeconds): void;

    /**
     * Remove o registro da sessão do armazenamento.
     */
    public function destroy(string $id): void;
}
