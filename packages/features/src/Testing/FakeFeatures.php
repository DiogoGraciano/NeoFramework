<?php
declare(strict_types=1);

namespace NeoFramework\Features\Testing;

use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Stores\InMemoryFeatureStore;
use PHPUnit\Framework\Assert;

/**
 * In-memory feature manager test double that records flag evaluations.
 */
final class FakeFeatures extends FeatureManager
{
    /** @var array<string,list<string>> */
    private array $checked = [];

    public function __construct(?InMemoryFeatureStore $store = null)
    {
        parent::__construct($store ?? new InMemoryFeatureStore());
    }

    public function set(string $name, mixed $value, IdentityInterface|string|null $scope = null): void
    {
        if ($value === false) {
            $this->deactivate($name, $scope);

            return;
        }

        $this->activate($name, $scope, $value);
    }

    public function assertActive(string $name, IdentityInterface|string|null $scope = null): void
    {
        $scopeKey = self::normalizeScope($scope);

        Assert::assertTrue(
            $this->evaluate($name, $scope)->active,
            "Expected feature '{$name}' to be active for scope '{$scopeKey}'."
        );
    }

    public function assertInactive(string $name, IdentityInterface|string|null $scope = null): void
    {
        $scopeKey = self::normalizeScope($scope);

        Assert::assertFalse(
            $this->evaluate($name, $scope)->active,
            "Expected feature '{$name}' to be inactive for scope '{$scopeKey}'."
        );
    }

    public function assertChecked(string $name, IdentityInterface|string|null $scope = null): void
    {
        if (func_num_args() < 2) {
            Assert::assertArrayHasKey(
                $name,
                $this->checked,
                "Expected feature '{$name}' to have been checked."
            );

            return;
        }

        $scopeKey = self::normalizeScope($scope);
        Assert::assertContains(
            $scopeKey,
            $this->checked[$name] ?? [],
            "Expected feature '{$name}' to have been checked for scope '{$scopeKey}'."
        );
    }

    public function assertNotChecked(string $name, IdentityInterface|string|null $scope = null): void
    {
        if (func_num_args() < 2) {
            Assert::assertArrayNotHasKey(
                $name,
                $this->checked,
                "Expected feature '{$name}' not to have been checked."
            );

            return;
        }

        $scopeKey = self::normalizeScope($scope);
        Assert::assertNotContains(
            $scopeKey,
            $this->checked[$name] ?? [],
            "Expected feature '{$name}' not to have been checked for scope '{$scopeKey}'."
        );
    }

    public function clearChecks(): void
    {
        $this->checked = [];
    }

    protected function recordCheck(string $name, string $scopeKey): void
    {
        $this->checked[$name][] = $scopeKey;
    }
}
