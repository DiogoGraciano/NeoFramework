<?php
declare(strict_types=1);

namespace NeoFramework\Features\Stores;

use DateInterval;
use InvalidArgumentException;
use NeoFramework\Features\FeatureStoreInterface;
use NeoFramework\Features\FeatureValue;
use Psr\Cache\CacheItemInterface;
use Psr\Cache\CacheItemPoolInterface;

/**
 * PSR-6 backed feature store.
 *
 * Maintains a separate key index so `purge()` and `allForScope()` never need
 * to clear unrelated entries from a shared cache pool.
 */
final readonly class CacheFeatureStore implements FeatureStoreInterface
{
    public function __construct(
        private CacheItemPoolInterface $pool,
        private string $prefix = 'neoframework_features_',
        private int|DateInterval|null $ttl = null,
    ) {
        if ($prefix === '' || preg_match('/^[A-Za-z0-9_.]+$/D', $prefix) !== 1) {
            throw new InvalidArgumentException("Invalid cache prefix: '{$prefix}'.");
        }
    }

    public function get(string $feature, string $scopeKey): ?FeatureValue
    {
        $item = $this->pool->getItem($this->itemKey($feature, $scopeKey));
        if (!$item->isHit()) {
            return null;
        }

        $payload = $item->get();
        if (!is_array($payload) || !array_key_exists('value', $payload)) {
            return null;
        }

        $active = isset($payload['active']) && is_bool($payload['active']) ? $payload['active'] : null;

        return new FeatureValue($payload['value'], $active);
    }

    public function set(string $feature, string $scopeKey, mixed $value): void
    {
        $resolved = $value instanceof FeatureValue ? $value : new FeatureValue($value);

        $item = $this->pool->getItem($this->itemKey($feature, $scopeKey));
        $item->set(['value' => $resolved->value, 'active' => $resolved->active]);
        if ($this->ttl !== null) {
            $item->expiresAfter($this->ttl);
        }
        $this->pool->save($item);

        $index = $this->readIndex();
        if (!isset($index[$feature][$scopeKey])) {
            $index[$feature][$scopeKey] = true;
            $this->writeIndex($index);
        }
    }

    public function delete(string $feature, string $scopeKey): void
    {
        $this->pool->deleteItem($this->itemKey($feature, $scopeKey));

        $index = $this->readIndex();
        if (!isset($index[$feature][$scopeKey])) {
            return;
        }

        unset($index[$feature][$scopeKey]);
        if ($index[$feature] === []) {
            unset($index[$feature]);
        }

        $this->writeIndex($index);
    }

    public function purge(?string $feature = null): void
    {
        $index = $this->readIndex();
        if ($index === []) {
            return;
        }

        if ($feature === null) {
            $keys = [];
            foreach ($index as $featureName => $scopes) {
                foreach (array_keys($scopes) as $scopeKey) {
                    $keys[] = $this->itemKey((string) $featureName, (string) $scopeKey);
                }
            }
            if ($keys !== []) {
                $this->pool->deleteItems($keys);
            }
            $this->pool->deleteItem($this->indexKey());

            return;
        }

        if (!isset($index[$feature])) {
            return;
        }

        $keys = [];
        foreach (array_keys($index[$feature]) as $scopeKey) {
            $keys[] = $this->itemKey($feature, (string) $scopeKey);
        }
        if ($keys !== []) {
            $this->pool->deleteItems($keys);
        }

        unset($index[$feature]);
        $this->writeIndex($index);
    }

    /** @return array<string,mixed> */
    public function allForScope(string $scopeKey): array
    {
        $index = $this->readIndex();
        $keyToFeature = [];

        foreach ($index as $feature => $scopes) {
            if (isset($scopes[$scopeKey])) {
                $featureName = (string) $feature;
                $keyToFeature[$this->itemKey($featureName, $scopeKey)] = $featureName;
            }
        }

        if ($keyToFeature === []) {
            return [];
        }

        $result = [];
        foreach ($this->pool->getItems(array_keys($keyToFeature)) as $key => $item) {
            if (!$item instanceof CacheItemInterface || !$item->isHit()) {
                continue;
            }

            $payload = $item->get();
            if (!is_array($payload) || !array_key_exists('value', $payload)) {
                continue;
            }

            $featureName = $keyToFeature[(string) $key] ?? null;
            if ($featureName !== null) {
                $result[$featureName] = $payload['value'];
            }
        }

        ksort($result);

        return $result;
    }

    /** @return array<string|int,array<string|int,bool>> */
    private function readIndex(): array
    {
        $item = $this->pool->getItem($this->indexKey());
        if (!$item->isHit()) {
            return [];
        }

        $raw = $item->get();

        return is_array($raw) ? $raw : [];
    }

    /** @param array<string|int,array<string|int,bool>> $index */
    private function writeIndex(array $index): void
    {
        $item = $this->pool->getItem($this->indexKey());
        $item->set($index);
        $this->pool->save($item);
    }

    private function itemKey(string $feature, string $scopeKey): string
    {
        return $this->prefix . 'item_' . hash('sha256', $feature . "\0" . $scopeKey);
    }

    private function indexKey(): string
    {
        return $this->prefix . 'index';
    }
}
