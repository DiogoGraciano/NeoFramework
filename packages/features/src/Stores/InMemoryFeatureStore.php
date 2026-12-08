<?php
declare(strict_types=1);

namespace NeoFramework\Features\Stores;

use NeoFramework\Features\FeatureStoreInterface;
use NeoFramework\Features\FeatureValue;

/** Ephemeral in-memory feature store for tests and single-process setups. */
final class InMemoryFeatureStore implements FeatureStoreInterface
{
    /** @var array<string,array<string,FeatureValue>> */
    private array $flags = [];

    public function get(string $feature, string $scopeKey): ?FeatureValue
    {
        return $this->flags[$feature][$scopeKey] ?? null;
    }

    public function set(string $feature, string $scopeKey, mixed $value): void
    {
        $this->flags[$feature][$scopeKey] = $value instanceof FeatureValue
            ? $value
            : new FeatureValue($value);
    }

    public function delete(string $feature, string $scopeKey): void
    {
        unset($this->flags[$feature][$scopeKey]);

        if (($this->flags[$feature] ?? []) === []) {
            unset($this->flags[$feature]);
        }
    }

    public function purge(?string $feature = null): void
    {
        if ($feature === null) {
            $this->flags = [];

            return;
        }

        unset($this->flags[$feature]);
    }

    /** @return array<string,mixed> */
    public function allForScope(string $scopeKey): array
    {
        $result = [];

        foreach ($this->flags as $feature => $scopes) {
            if (isset($scopes[$scopeKey])) {
                $result[(string) $feature] = $scopes[$scopeKey]->value;
            }
        }

        ksort($result);

        return $result;
    }
}
