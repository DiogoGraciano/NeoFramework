<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use RuntimeException;
use Throwable;

/**
 * Exceção lançada quando um transport HTTP de e-mail falha na entrega ou configuração.
 */
final class TransportException extends RuntimeException
{
    public function __construct(
        string $message = '',
        public readonly int $statusCode = 0,
        public readonly string $provider = '',
        public readonly string $responseBody = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * Cria uma exceção padronizada a partir de uma resposta HTTP não-2xx.
     */
    public static function fromHttpError(string $provider, int $statusCode, string $responseBody): self
    {
        $snippet = trim($responseBody);
        if (strlen($snippet) > 300) {
            $snippet = substr($snippet, 0, 300) . '...';
        }

        $message = $snippet !== ''
            ? sprintf('%s API returned HTTP %d: %s', $provider, $statusCode, $snippet)
            : sprintf('%s API returned HTTP %d.', $provider, $statusCode);

        return new self($message, $statusCode, $provider, $responseBody);
    }
}
