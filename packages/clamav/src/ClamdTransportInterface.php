<?php
declare(strict_types=1);

namespace NeoFramework\ClamAv;

/**
 * Contrato de transporte para comunicação com o daemon clamd.
 */
interface ClamdTransportInterface
{
    /** Verifica se o daemon responde ao comando PING. */
    public function ping(): bool;

    /**
     * Consulta a versão reportada pelo daemon clamd.
     *
     * @throws ClamAvException em falhas de conexão, escrita ou leitura
     */
    public function version(): string;

    /**
     * Envia o conteúdo do arquivo em streaming para inspeção pelo daemon.
     *
     * @throws ClamAvException quando o arquivo é ilegível ou há falha de comunicação
     */
    public function scanStream(string $filePath): string;
}
