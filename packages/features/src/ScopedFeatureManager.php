<?php
declare(strict_types=1);

namespace NeoFramework\Features;

use NeoFramework\Core\Auth\IdentityInterface;

/** Feature manager proxy bound to a single evaluation scope. */
final readonly class ScopedFeatureManager
{
    public function __construct(
        private FeatureManager $manager,
        private IdentityInterface|string|null $scope,
    ) {}

    public function active(string $name): bool
    {
        return $this->manager->active($name, $this->scope);
    }

    public function inactive(string $name): bool
    {
        return $this->manager->inactive($name, $this->scope);
    }

    public function value(string $name): mixed
    {
        return $this->manager->value($name, $this->scope);
    }

    public function activate(string $name, mixed $value = true): void
    {
        $this->manager->activate($name, $this->scope, $value);
    }

    public function deactivate(string $name): void
    {
        $this->manager->deactivate($name, $this->scope);
    }

    public function forget(string $name): void
    {
        $this->manager->forget($name, $this->scope);
    }

    /** @return array<string,mixed> */
    public function all(): array
    {
        return $this->manager->all($this->scope);
    }
}
