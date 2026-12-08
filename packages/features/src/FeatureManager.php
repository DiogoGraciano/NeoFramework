<?php
declare(strict_types=1);

namespace NeoFramework\Features;

use InvalidArgumentException;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Features\Stores\InMemoryFeatureStore;
use WeakMap;

/**
 * Evaluates and manages feature flags with per-request memoization.
 *
 * When running inside an HTTP request scope, memoized evaluations are kept in
 * `RequestScopeContext::current()` so persistent workers never leak flags across
 * requests or Swoole coroutines.
 */
class FeatureManager implements ResettableInterface
{
    private const GLOBAL_SCOPE = '__global__';
    private const REQUEST_SCOPE_KEY = 'neoframework.features.memo';

    /** @var array<string,bool|callable(IdentityInterface|string|null):mixed> */
    private array $resolvers = [];

    /** @var array<string,array<string,FeatureValue>> */
    private array $localMemo = [];

    public function __construct(
        private readonly FeatureStoreInterface $store = new InMemoryFeatureStore(),
    ) {}

    /** @param bool|callable(IdentityInterface|string|null):mixed $resolver */
    public function define(string $name, bool|callable $resolver): self
    {
        if ($name === '') {
            throw new InvalidArgumentException('Feature name cannot be empty.');
        }

        $this->resolvers[$name] = $resolver;
        $this->invalidateMemo($name);

        return $this;
    }

    /** Registers a deterministic percentage rollout sticky per scope key. */
    public function defineRollout(string $name, int $percentage): self
    {
        if ($name === '') {
            throw new InvalidArgumentException('Feature name cannot be empty.');
        }
        if ($percentage < 0 || $percentage > 100) {
            throw new InvalidArgumentException("Rollout percentage must be between 0 and 100, got {$percentage}.");
        }

        return $this->define($name, static function (IdentityInterface|string|null $scope) use ($name, $percentage): bool {
            if ($percentage === 0) {
                return false;
            }
            if ($percentage === 100) {
                return true;
            }

            $scopeKey = self::normalizeScope($scope);
            $unpacked = unpack('N', hash('sha256', $name . ':' . $scopeKey, true));
            $bucket = (is_array($unpacked) ? (int) ($unpacked[1] ?? 0) : 0) % 100;

            return $bucket < $percentage;
        });
    }

    public function for(IdentityInterface|string|null $scope): ScopedFeatureManager
    {
        return new ScopedFeatureManager($this, $scope);
    }

    public function active(string $name, IdentityInterface|string|null $scope = null): bool
    {
        $this->recordCheck($name, self::normalizeScope($scope));

        return $this->evaluate($name, $scope)->active;
    }

    public function inactive(string $name, IdentityInterface|string|null $scope = null): bool
    {
        return !$this->active($name, $scope);
    }

    public function value(string $name, IdentityInterface|string|null $scope = null): mixed
    {
        $this->recordCheck($name, self::normalizeScope($scope));

        return $this->evaluate($name, $scope)->value;
    }

    public function activate(string $name, IdentityInterface|string|null $scope = null, mixed $value = true): void
    {
        $scopeKey = self::normalizeScope($scope);
        $this->store->set($name, $scopeKey, $value);
        $this->invalidateMemo($name, $scopeKey === self::GLOBAL_SCOPE ? null : $scopeKey);
    }

    public function deactivate(string $name, IdentityInterface|string|null $scope = null): void
    {
        $scopeKey = self::normalizeScope($scope);
        $this->store->set($name, $scopeKey, false);
        $this->invalidateMemo($name, $scopeKey === self::GLOBAL_SCOPE ? null : $scopeKey);
    }

    public function forget(string $name, IdentityInterface|string|null $scope = null): void
    {
        $scopeKey = self::normalizeScope($scope);
        $this->store->delete($name, $scopeKey);
        $this->invalidateMemo($name, $scopeKey === self::GLOBAL_SCOPE ? null : $scopeKey);
    }

    /** @return array<string,mixed> */
    public function all(IdentityInterface|string|null $scope = null): array
    {
        $scopeKey = self::normalizeScope($scope);
        $global = $scopeKey === self::GLOBAL_SCOPE ? [] : $this->store->allForScope(self::GLOBAL_SCOPE);
        $scoped = $this->store->allForScope($scopeKey);

        $result = $global;
        foreach ($scoped as $name => $value) {
            $result[(string) $name] = $value;
        }

        foreach (array_keys($this->resolvers) as $name) {
            $featureName = (string) $name;
            if (!array_key_exists($featureName, $result)) {
                $result[$featureName] = $this->evaluate($featureName, $scope)->value;
            }
        }

        ksort($result);

        return $result;
    }

    public function purge(?string $feature = null): void
    {
        $this->store->purge($feature);
        $this->invalidateMemo($feature);
    }

    public function reset(): void
    {
        $this->invalidateMemo();
    }

    public static function normalizeScope(IdentityInterface|string|null $scope): string
    {
        if ($scope === null) {
            return self::GLOBAL_SCOPE;
        }
        if ($scope instanceof IdentityInterface) {
            return 'identity:' . $scope->id();
        }

        return $scope;
    }

    protected function recordCheck(string $name, string $scopeKey): void
    {
    }

    protected function evaluate(string $name, IdentityInterface|string|null $scope = null): FeatureValue
    {
        $scopeKey = self::normalizeScope($scope);
        $cached = $this->memoGet($name, $scopeKey);
        if ($cached !== null) {
            return $cached;
        }

        $resolved = $this->store->get($name, $scopeKey);
        if ($resolved === null && $scopeKey !== self::GLOBAL_SCOPE) {
            $resolved = $this->store->get($name, self::GLOBAL_SCOPE);
        }

        if ($resolved === null && array_key_exists($name, $this->resolvers)) {
            $resolver = $this->resolvers[$name];
            $raw = is_bool($resolver) ? $resolver : $resolver($scope);
            $resolved = $raw instanceof FeatureValue ? $raw : new FeatureValue($raw);
        }

        $resolved ??= new FeatureValue(false, false);
        $this->memoSet($name, $scopeKey, $resolved);

        return $resolved;
    }

    private function memoGet(string $name, string $scopeKey): ?FeatureValue
    {
        $requestScope = RequestScopeContext::current();
        if ($requestScope !== null) {
            $map = $requestScope->get(self::REQUEST_SCOPE_KEY);
            if (!$map instanceof WeakMap) {
                return null;
            }

            /** @var array<string,array<string,FeatureValue>> $bucket */
            $bucket = $map[$this] ?? [];

            return $bucket[$name][$scopeKey] ?? null;
        }

        return $this->localMemo[$name][$scopeKey] ?? null;
    }

    private function memoSet(string $name, string $scopeKey, FeatureValue $value): void
    {
        $requestScope = RequestScopeContext::current();
        if ($requestScope !== null) {
            $map = $requestScope->get(self::REQUEST_SCOPE_KEY);
            if (!$map instanceof WeakMap) {
                $map = new WeakMap();
                $requestScope->set(self::REQUEST_SCOPE_KEY, $map);
            }

            /** @var array<string,array<string,FeatureValue>> $bucket */
            $bucket = $map[$this] ?? [];
            $bucket[$name][$scopeKey] = $value;
            $map[$this] = $bucket;

            return;
        }

        $this->localMemo[$name][$scopeKey] = $value;
    }

    private function invalidateMemo(?string $name = null, ?string $scopeKey = null): void
    {
        if ($name === null) {
            $this->localMemo = [];
        } elseif ($scopeKey === null) {
            unset($this->localMemo[$name]);
        } else {
            unset($this->localMemo[$name][$scopeKey]);
        }

        $requestScope = RequestScopeContext::current();
        if ($requestScope === null) {
            return;
        }

        $map = $requestScope->get(self::REQUEST_SCOPE_KEY);
        if (!$map instanceof WeakMap || !isset($map[$this])) {
            return;
        }

        if ($name === null) {
            unset($map[$this]);

            return;
        }

        /** @var array<string,array<string,FeatureValue>> $bucket */
        $bucket = $map[$this];
        if ($scopeKey === null) {
            unset($bucket[$name]);
        } else {
            unset($bucket[$name][$scopeKey]);
        }
        $map[$this] = $bucket;
    }
}
