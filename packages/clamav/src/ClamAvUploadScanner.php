<?php
declare(strict_types=1);

namespace NeoFramework\ClamAv;

use NeoFramework\Core\Storage\UploadRejectedException;
use NeoFramework\Core\Storage\UploadScannerInterface;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;

/**
 * Scanner de uploads integrado ao daemon ClamAV (clamd).
 *
 * Opera em modo fail-closed por padrão e nunca expõe caminhos do servidor,
 * endereços do daemon ou nomes de assinatura na exceção voltada ao cliente.
 */
final readonly class ClamAvUploadScanner implements UploadScannerInterface
{
    private LoggerInterface $logger;

    /** @var list<string> */
    private array $skipMimeTypes;

    /**
     * @param list<string> $skipMimeTypes Tipos MIME que dispensam inspeção pelo ClamAV
     */
    public function __construct(
        private ClamdTransportInterface $transport,
        ?LoggerInterface $logger = null,
        private bool $failOpen = false,
        array $skipMimeTypes = [],
    ) {
        $this->logger = $logger ?? new NullLogger();

        $normalized = [];
        foreach ($skipMimeTypes as $mimeType) {
            $value = strtolower(trim($mimeType));
            if ($value !== '') {
                $normalized[] = $value;
            }
        }
        $this->skipMimeTypes = array_values(array_unique($normalized));
    }

    public function scan(string $temporaryPath, string $mimeType): void
    {
        if ($temporaryPath === '' || !is_file($temporaryPath) || !is_readable($temporaryPath)) {
            $this->logger->error('Arquivo temporário de upload indisponível para escaneamento ClamAV.', [
                'mime_type' => $mimeType,
            ]);

            throw new UploadRejectedException('Não foi possível verificar a segurança do arquivo enviado.');
        }

        if ($this->shouldSkipMimeType($mimeType)) {
            return;
        }

        try {
            $result = $this->scanWithResult($temporaryPath);
        } catch (ClamAvException $exception) {
            if ($this->failOpen) {
                $this->logger->warning('Falha no escaneamento ClamAV; upload permitido em modo fail-open.', [
                    'mime_type' => $mimeType,
                    'error' => $exception->getMessage(),
                ]);

                return;
            }

            $this->logger->error('Falha no escaneamento ClamAV; upload recusado em modo fail-closed.', [
                'mime_type' => $mimeType,
                'error' => $exception->getMessage(),
            ]);

            throw new UploadRejectedException('Não foi possível verificar a segurança do arquivo enviado.');
        }

        if (!$result->clean) {
            $this->logger->warning('Upload bloqueado por assinatura detectada pelo ClamAV.', [
                'signature' => $result->signature,
                'mime_type' => $mimeType,
            ]);

            throw new UploadRejectedException('O arquivo enviado foi recusado pela verificação de segurança.');
        }
    }

    /**
     * Executa o escaneamento via transporte configurado e retorna o resultado estruturado.
     *
     * @throws ClamAvException quando ocorre falha de transporte ou resposta inválida do daemon
     */
    public function scanWithResult(string $filePath): ScanResult
    {
        return $this->parseResponse($this->transport->scanStream($filePath));
    }

    private function shouldSkipMimeType(string $mimeType): bool
    {
        if ($this->skipMimeTypes === []) {
            return false;
        }

        $normalized = strtolower(trim(explode(';', $mimeType, 2)[0]));

        return $normalized !== '' && in_array($normalized, $this->skipMimeTypes, true);
    }

    private function parseResponse(string $rawResponse): ScanResult
    {
        $normalized = trim(str_replace("\0", '', $rawResponse));
        if ($normalized === '') {
            throw new ClamAvException('Resposta vazia recebida do daemon clamd.');
        }

        $payload = $normalized;
        if (preg_match('/^[^:]+:\s+(.+)$/', $normalized, $prefixMatches) === 1) {
            $payload = trim($prefixMatches[1]);
        } elseif (preg_match('/^[^:]+:\s*$/', $normalized) === 1) {
            throw new ClamAvException(sprintf('Resposta malformada recebida do daemon clamd: %s', $normalized));
        }

        if ($payload === 'OK') {
            return new ScanResult(
                clean: true,
                signature: null,
                rawResponse: $normalized,
            );
        }

        if (preg_match('/^(.+?)\s+FOUND$/', $payload, $foundMatches) === 1) {
            $signature = trim($foundMatches[1]);
            if ($signature === '') {
                throw new ClamAvException(sprintf('Resposta malformada recebida do daemon clamd: %s', $normalized));
            }

            return new ScanResult(
                clean: false,
                signature: $signature,
                rawResponse: $normalized,
            );
        }

        throw new ClamAvException(sprintf('Resposta inesperada ou erro do daemon clamd: %s', $normalized));
    }
}
