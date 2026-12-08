<?php
declare(strict_types=1);

namespace NeoFramework\Tinker;

use NeoFramework\Core\Config\ConfigRepository;
use NeoFramework\Core\Config\ConfigRepositoryInterface;
use NeoFramework\Core\Container;
use NeoFramework\Core\Support\ProjectRoot;
use Throwable;

/**
 * Builds the initial variable scope exposed inside a Tinker REPL session.
 */
final class TinkerContext
{
    /**
     * @param array<string,mixed> $extraVariables
     */
    public function __construct(
        private readonly ?Container $container = null,
        private readonly ?ConfigRepositoryInterface $config = null,
        private readonly array $extraVariables = [],
        private readonly ?string $projectRoot = null,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function variables(): array
    {
        $variables = [
            'container' => $this->resolveContainer(),
            'config' => $this->resolveConfig(),
        ];

        foreach ($this->extraVariables as $name => $value) {
            if (
                is_string($name)
                && $name !== 'this'
                && preg_match('/^[A-Za-z_\x80-\xff][A-Za-z0-9_\x80-\xff]*$/', $name) === 1
            ) {
                $variables[$name] = $value;
            }
        }

        return $variables;
    }

    private function resolveContainer(): Container
    {
        return $this->container ?? new Container();
    }

    private function resolveConfig(): ConfigRepositoryInterface
    {
        if ($this->config !== null) {
            return $this->config;
        }

        $root = $this->resolveRoot();

        try {
            return ConfigRepository::fromRoot($root);
        } catch (Throwable) {
            return new ConfigRepository($root, [], false);
        }
    }

    private function resolveRoot(): string
    {
        if ($this->projectRoot !== null && $this->projectRoot !== '') {
            return $this->projectRoot;
        }

        return ProjectRoot::path();
    }
}
