<?php
declare(strict_types=1);

namespace NeoFramework\OAuth;

use InvalidArgumentException;
use NeoFramework\OAuth\Exceptions\OAuthException;

/** Registro e resolvedor central de providers OAuth2/OIDC por nome. */
final class OAuthManager
{
    /** @var array<string, OAuthProviderInterface> */
    private array $resolved = [];

    /** @var array<string, callable(): OAuthProviderInterface> */
    private array $factories = [];

    /**
     * @param array<int|string, OAuthProviderInterface|callable(): OAuthProviderInterface> $providers
     */
    public function __construct(array $providers = [])
    {
        foreach ($providers as $name => $provider) {
            if (is_string($name)) {
                $this->register($name, $provider);
            } elseif ($provider instanceof OAuthProviderInterface) {
                $this->register($provider->name(), $provider);
            } else {
                throw new InvalidArgumentException('OAuth provider factories must be keyed by driver name.');
            }
        }
    }

    /**
     * @param OAuthProviderInterface|callable(): OAuthProviderInterface $provider
     */
    public function register(string $name, OAuthProviderInterface|callable $provider): self
    {
        if ($name === '') {
            throw new InvalidArgumentException('OAuth driver name cannot be empty.');
        }

        if ($provider instanceof OAuthProviderInterface) {
            $this->resolved[$name] = $provider;
            unset($this->factories[$name]);
        } else {
            $this->factories[$name] = $provider;
            unset($this->resolved[$name]);
        }

        return $this;
    }

    public function registerProvider(OAuthProviderInterface $provider): self
    {
        return $this->register($provider->name(), $provider);
    }

    public function has(string $name): bool
    {
        return isset($this->resolved[$name]) || isset($this->factories[$name]);
    }

    public function driver(string $name): OAuthProviderInterface
    {
        if (isset($this->resolved[$name])) {
            return $this->resolved[$name];
        }

        if (!isset($this->factories[$name])) {
            throw new OAuthException(sprintf('OAuth driver "%s" is not registered.', $name));
        }

        $provider = ($this->factories[$name])();
        if (!$provider instanceof OAuthProviderInterface) {
            throw new OAuthException(sprintf('Factory for OAuth driver "%s" did not return an OAuthProviderInterface.', $name));
        }

        return $this->resolved[$name] = $provider;
    }

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return array_values(array_unique([
            ...array_keys($this->resolved),
            ...array_keys($this->factories),
        ]));
    }
}
