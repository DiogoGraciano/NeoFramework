<?php
declare(strict_types=1);

namespace NeoFramework\QueueSqs;

use GuzzleHttp\Psr7\Uri;
use InvalidArgumentException;
use SensitiveParameter;

/**
 * Configuração tipada para o cliente AWS SQS (produção e endpoints compatíveis como LocalStack/ElasticMQ).
 */
final readonly class SqsConfig
{
    public string $region;
    public string $accessKeyId;
    public string $secretAccessKey;
    public string $queueUrlPrefix;
    public ?string $sessionToken;
    public ?string $endpoint;
    public int $visibilityTimeout;
    public int $waitTimeSeconds;
    public ?string $deadLetterQueueSuffix;
    public int $baseRetryDelaySeconds;
    public int $maxRetryDelaySeconds;

    public function __construct(
        string $region,
        #[SensitiveParameter] string $accessKeyId,
        #[SensitiveParameter] string $secretAccessKey,
        string $queueUrlPrefix,
        #[SensitiveParameter] ?string $sessionToken = null,
        ?string $endpoint = null,
        int $visibilityTimeout = 60,
        int $waitTimeSeconds = 0,
        ?string $deadLetterQueueSuffix = '-dlq',
        int $baseRetryDelaySeconds = 5,
        int $maxRetryDelaySeconds = 900,
    ) {
        $trimmedRegion = trim($region);
        $trimmedAccessKeyId = trim($accessKeyId);
        $trimmedSecretAccessKey = trim($secretAccessKey);
        $trimmedQueuePrefix = rtrim(trim($queueUrlPrefix), '/');
        $trimmedSessionToken = $sessionToken !== null ? trim($sessionToken) : null;
        $trimmedEndpoint = $endpoint !== null ? rtrim(trim($endpoint), '/') : null;
        $trimmedDlqSuffix = $deadLetterQueueSuffix !== null ? trim($deadLetterQueueSuffix) : null;

        if ($trimmedRegion === '') {
            throw new InvalidArgumentException('AWS SQS region must not be empty.');
        }

        if ($trimmedAccessKeyId === '') {
            throw new InvalidArgumentException('AWS access key ID must not be empty.');
        }

        if ($trimmedSecretAccessKey === '') {
            throw new InvalidArgumentException('AWS secret access key must not be empty.');
        }

        if ($trimmedQueuePrefix === '') {
            throw new InvalidArgumentException('SQS queueUrlPrefix must not be empty.');
        }

        self::assertValidUrl($trimmedQueuePrefix, 'queueUrlPrefix');

        if ($trimmedEndpoint !== null && $trimmedEndpoint !== '') {
            self::assertValidUrl($trimmedEndpoint, 'endpoint');
        } else {
            $trimmedEndpoint = null;
        }

        if ($visibilityTimeout < 0 || $visibilityTimeout > 43200) {
            throw new InvalidArgumentException('SQS visibilityTimeout must be between 0 and 43200 seconds.');
        }

        if ($waitTimeSeconds < 0 || $waitTimeSeconds > 20) {
            throw new InvalidArgumentException('SQS waitTimeSeconds must be between 0 and 20 seconds.');
        }

        if ($baseRetryDelaySeconds < 0 || $baseRetryDelaySeconds > 900) {
            throw new InvalidArgumentException('SQS baseRetryDelaySeconds must be between 0 and 900 seconds.');
        }

        if ($maxRetryDelaySeconds < 0 || $maxRetryDelaySeconds > 900) {
            throw new InvalidArgumentException('SQS maxRetryDelaySeconds must be between 0 and 900 seconds.');
        }

        $this->region = $trimmedRegion;
        $this->accessKeyId = $trimmedAccessKeyId;
        $this->secretAccessKey = $trimmedSecretAccessKey;
        $this->queueUrlPrefix = $trimmedQueuePrefix;
        $this->sessionToken = $trimmedSessionToken !== '' ? $trimmedSessionToken : null;
        $this->endpoint = $trimmedEndpoint;
        $this->visibilityTimeout = $visibilityTimeout;
        $this->waitTimeSeconds = $waitTimeSeconds;
        $this->deadLetterQueueSuffix = $trimmedDlqSuffix !== '' ? $trimmedDlqSuffix : null;
        $this->baseRetryDelaySeconds = $baseRetryDelaySeconds;
        $this->maxRetryDelaySeconds = $maxRetryDelaySeconds;
    }

    /**
     * Resolve a URL completa da fila SQS a partir do nome lógico ou URL absoluta.
     */
    public function queueUrl(string $queue): string
    {
        $trimmedQueue = trim($queue);
        if ($trimmedQueue === '') {
            throw new InvalidArgumentException('SQS queue name must not be empty.');
        }

        if (str_starts_with($trimmedQueue, 'https://') || str_starts_with($trimmedQueue, 'http://')) {
            return $trimmedQueue;
        }

        return $this->queueUrlPrefix . '/' . ltrim($trimmedQueue, '/');
    }

    /**
     * Retorna a URL base do endpoint HTTP do SQS para requisições JSON 1.0.
     */
    public function endpointUrl(): string
    {
        if ($this->endpoint !== null) {
            $uri = new Uri($this->endpoint);

            return $uri->getPath() === '' ? $this->endpoint . '/' : $this->endpoint;
        }

        return sprintf('https://sqs.%s.amazonaws.com/', $this->region);
    }

    private static function assertValidUrl(string $url, string $field): void
    {
        $uri = new Uri($url);
        if ($uri->getScheme() === '' || $uri->getHost() === '') {
            throw new InvalidArgumentException(sprintf('SQS %s must be a valid absolute URL.', $field));
        }
    }
}
