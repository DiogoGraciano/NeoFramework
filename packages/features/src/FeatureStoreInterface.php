<?php
declare(strict_types=1);

namespace NeoFramework\Features;

/** Persistent or in-memory storage contract for feature flag overrides. */
interface FeatureStoreInterface
{
    public function get(string $feature, string $scopeKey): ?FeatureValue;

    public function set(string $feature, string $scopeKey, mixed $value): void;

    public function delete(string $feature, string $scopeKey): void;

    public function purge(?string $feature = null): void;

    /** @return array<string,mixed> */
    public function allForScope(string $scopeKey): array;
}
