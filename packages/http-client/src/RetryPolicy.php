<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient;

use Closure;
use InvalidArgumentException;
use Psr\Http\Message\ResponseInterface;
use Throwable;

/**
 * Política imutável de retentativas com backoff exponencial, jitter e Retry-After.
 */
final readonly class RetryPolicy
{
    /** @var list<int> */
    public array $retryStatuses;

    /** @var Closure(int):void */
    private Closure $sleeper;

    /**
     * @param list<int> $retryStatuses
     * @param (callable(int):void)|null $sleeper
     */
    public function __construct(
        public int $maxAttempts = 3,
        public int $baseDelayMs = 100,
        public float $multiplier = 2.0,
        public int $maxDelayMs = 10_000,
        public bool $jitter = true,
        array $retryStatuses = [408, 429, 500, 502, 503, 504],
        public bool $retryOnExceptions = true,
        ?callable $sleeper = null,
    ) {
        if ($maxAttempts < 1) {
            throw new InvalidArgumentException('maxAttempts must be at least 1.');
        }

        if ($baseDelayMs < 0) {
            throw new InvalidArgumentException('baseDelayMs must be non-negative.');
        }

        if ($multiplier < 1.0) {
            throw new InvalidArgumentException('multiplier must be at least 1.0.');
        }

        if ($maxDelayMs < 0) {
            throw new InvalidArgumentException('maxDelayMs must be non-negative.');
        }

        $this->retryStatuses = array_values(array_map(static fn (int $status): int => $status, $retryStatuses));
        $this->sleeper = $sleeper !== null
            ? Closure::fromCallable($sleeper)
            : static function (int $ms): void {
                usleep($ms * 1000);
            };
    }

    public function shouldRetryResponse(ResponseInterface $response, int $attempt): bool
    {
        return $attempt < $this->maxAttempts
            && in_array($response->getStatusCode(), $this->retryStatuses, true);
    }

    public function shouldRetryException(Throwable $exception, int $attempt): bool
    {
        return $this->retryOnExceptions && $attempt < $this->maxAttempts;
    }

    /**
     * Calcula o atraso em milissegundos para a tentativa informada (1-indexed).
     *
     * Respeita o header numérico `Retry-After` (em segundos), limitado a `$maxDelayMs`.
     */
    public function delayForAttempt(int $attempt, ?ResponseInterface $response = null): int
    {
        if ($response !== null && $response->hasHeader('Retry-After')) {
            $retryAfter = trim($response->getHeaderLine('Retry-After'));

            if ($retryAfter !== '' && preg_match('/^\d+(?:\.\d+)?$/', $retryAfter) === 1) {
                $retryAfterMs = (int) round(((float) $retryAfter) * 1000);

                return min($this->maxDelayMs, max(0, $retryAfterMs));
            }
        }

        $exponent = max(0, $attempt - 1);
        $rawDelay = $this->baseDelayMs * ($this->multiplier ** $exponent);
        $delay = min($this->maxDelayMs, (int) round($rawDelay));

        if (!$this->jitter || $delay <= 0) {
            return $delay;
        }

        return random_int(intdiv($delay, 2), $delay);
    }

    public function sleep(int $delayMs): void
    {
        if ($delayMs <= 0) {
            return;
        }

        ($this->sleeper)($delayMs);
    }
}
