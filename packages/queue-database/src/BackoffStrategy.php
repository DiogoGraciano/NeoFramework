<?php
declare(strict_types=1);

namespace NeoFramework\QueueDatabase;

use InvalidArgumentException;

/**
 * Estratégia imutável de cálculo de atraso (em segundos) entre retentativas de jobs.
 */
final readonly class BackoffStrategy
{
    public const string STRATEGY_FIXED = 'fixed';
    public const string STRATEGY_LINEAR = 'linear';
    public const string STRATEGY_EXPONENTIAL = 'exponential';

    public function __construct(
        public string $strategy = self::STRATEGY_EXPONENTIAL,
        public int $baseSeconds = 5,
        public float $multiplier = 2.0,
        public ?int $maxSeconds = null,
    ) {
        if (!in_array($strategy, [self::STRATEGY_FIXED, self::STRATEGY_LINEAR, self::STRATEGY_EXPONENTIAL], true)) {
            throw new InvalidArgumentException("Unsupported backoff strategy: '{$strategy}'.");
        }

        if ($baseSeconds < 0) {
            throw new InvalidArgumentException('Backoff baseSeconds must be non-negative.');
        }

        if ($multiplier < 1.0) {
            throw new InvalidArgumentException('Backoff multiplier must be at least 1.0.');
        }

        if ($maxSeconds !== null && $maxSeconds < 0) {
            throw new InvalidArgumentException('Backoff maxSeconds must be non-negative.');
        }
    }

    public static function fixed(int $seconds = 5): self
    {
        return new self(
            strategy: self::STRATEGY_FIXED,
            baseSeconds: $seconds,
        );
    }

    public static function linear(int $baseSeconds = 5, ?int $maxSeconds = null): self
    {
        return new self(
            strategy: self::STRATEGY_LINEAR,
            baseSeconds: $baseSeconds,
            maxSeconds: $maxSeconds,
        );
    }

    public static function exponential(
        int $baseSeconds = 5,
        float $multiplier = 2.0,
        ?int $maxSeconds = null,
    ): self {
        return new self(
            strategy: self::STRATEGY_EXPONENTIAL,
            baseSeconds: $baseSeconds,
            multiplier: $multiplier,
            maxSeconds: $maxSeconds,
        );
    }

    /**
     * Calcula o atraso em segundos para a tentativa informada (1-indexed).
     */
    public function delayForAttempt(int $attempt): int
    {
        $effectiveAttempt = max(1, $attempt);

        $raw = match ($this->strategy) {
            self::STRATEGY_FIXED => (float) $this->baseSeconds,
            self::STRATEGY_LINEAR => (float) $this->baseSeconds * $effectiveAttempt,
            self::STRATEGY_EXPONENTIAL => (float) $this->baseSeconds * ($this->multiplier ** ($effectiveAttempt - 1)),
            default => (float) $this->baseSeconds,
        };

        if ($this->maxSeconds !== null && $raw >= (float) $this->maxSeconds) {
            return $this->maxSeconds;
        }

        if (is_infinite($raw) || $raw >= (float) PHP_INT_MAX) {
            return PHP_INT_MAX;
        }

        return max(0, (int) round($raw));
    }
}
