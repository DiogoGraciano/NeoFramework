<?php
declare(strict_types=1);

namespace NeoFramework\Inspector;

/**
 * Recursively redacts sensitive keys from inspection payloads.
 */
final readonly class PayloadRedactor
{
    public const string REDACTED = '[REDACTED]';

    /** @var list<string> */
    public const array DEFAULT_SENSITIVE_KEYS = [
        'password',
        'passwd',
        'secret',
        'token',
        'authorization',
        'cookie',
        'set-cookie',
        'api_key',
        'apikey',
        'credit_card',
        'card_number',
        'cvv',
        'cpf',
        'ssn',
    ];

    /** @var list<string> */
    private array $sensitiveKeys;

    /**
     * @param list<string> $sensitiveKeys
     */
    public function __construct(
        array $sensitiveKeys = self::DEFAULT_SENSITIVE_KEYS,
        private string $replacement = self::REDACTED,
    ) {
        $normalized = [];
        foreach ($sensitiveKeys as $key) {
            $lower = strtolower(trim($key));
            if ($lower !== '') {
                $normalized[] = $lower;
            }
        }

        $this->sensitiveKeys = array_values(array_unique($normalized));
    }

    /**
     * @param  array<array-key,mixed> $payload
     * @return array<array-key,mixed>
     */
    public function redact(array $payload): array
    {
        $redacted = [];

        foreach ($payload as $key => $value) {
            if (is_string($key) && $this->isSensitiveKey($key)) {
                $redacted[$key] = $this->replacement;
                continue;
            }

            if (is_array($value)) {
                $redacted[$key] = $this->redact($value);
                continue;
            }

            $redacted[$key] = $value;
        }

        return $redacted;
    }

    public function isSensitiveKey(string $key): bool
    {
        $lower = strtolower($key);
        $underscored = str_replace('-', '_', $lower);

        foreach ($this->sensitiveKeys as $sensitive) {
            if (
                $lower === $sensitive
                || $underscored === $sensitive
                || str_contains($lower, $sensitive)
                || str_contains($underscored, $sensitive)
            ) {
                return true;
            }
        }

        return false;
    }
}
