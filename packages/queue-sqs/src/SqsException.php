<?php
declare(strict_types=1);

namespace NeoFramework\QueueSqs;

use RuntimeException;
use Throwable;

/**
 * Exceção lançada quando uma operação na API AWS SQS falha ou retorna resposta inválida.
 */
final class SqsException extends RuntimeException
{
    public function __construct(
        string $message = '',
        public readonly ?string $awsCode = null,
        public readonly int $statusCode = 0,
        public readonly string $responseBody = '',
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, $statusCode, $previous);
    }

    /**
     * Cria uma SqsException a partir de uma resposta HTTP não-2xx do SQS.
     */
    public static function fromHttpResponse(
        string $action,
        int $statusCode,
        string $responseBody,
        ?string $headerErrorType = null,
    ): self {
        $awsCode = null;
        $detail = trim($responseBody);

        $decoded = json_decode($responseBody, true);
        if (is_array($decoded)) {
            $rawType = $decoded['__type'] ?? $decoded['code'] ?? $decoded['Code'] ?? $headerErrorType;
            if (is_string($rawType) && trim($rawType) !== '') {
                $awsCode = self::normalizeErrorCode($rawType);
            }

            $rawMessage = $decoded['message'] ?? $decoded['Message'] ?? null;
            if (is_string($rawMessage) && trim($rawMessage) !== '') {
                $detail = trim($rawMessage);
            }
        } elseif ($headerErrorType !== null && trim($headerErrorType) !== '') {
            $awsCode = self::normalizeErrorCode($headerErrorType);
        }

        if (strlen($detail) > 300) {
            $detail = substr($detail, 0, 300) . '...';
        }

        $codePart = $awsCode !== null ? ', ' . $awsCode : '';
        $message = $detail !== ''
            ? sprintf('SQS %s failed (HTTP %d%s): %s', $action, $statusCode, $codePart, $detail)
            : sprintf('SQS %s failed (HTTP %d%s).', $action, $statusCode, $codePart);

        return new self($message, $awsCode, $statusCode, $responseBody);
    }

    private static function normalizeErrorCode(string $rawCode): string
    {
        $code = trim($rawCode);

        $colonPos = strpos($code, ':');
        if ($colonPos !== false) {
            $code = substr($code, 0, $colonPos);
        }

        $hashPos = strrpos($code, '#');
        if ($hashPos !== false) {
            $code = substr($code, $hashPos + 1);
        }

        return trim($code);
    }
}
