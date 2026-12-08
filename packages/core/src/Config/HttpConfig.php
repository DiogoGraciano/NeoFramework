<?php

declare(strict_types=1);

namespace NeoFramework\Core\Config;

final readonly class HttpConfig
{
    /**
     * @param list<string> $trustedProxies
     * @param list<string> $trustedHosts
     */
    private function __construct(
        public string $basePath,
        public array $trustedProxies,
        public array $trustedHosts,
        public bool $requestId = true,
    ) {
    }

    public static function from(ConfigRepositoryInterface $config): self
    {
        $basePath = $config->get('http.base_path');
        if ($basePath !== null && !is_string($basePath)) {
            throw new ConfigurationException("Configuration key 'http.base_path' must be a string or null.");
        }

        $requestId = $config->get('http.request_id');
        if ($requestId !== null && !is_bool($requestId)) {
            throw new ConfigurationException("Configuration key 'http.request_id' must be a boolean or null.");
        }

        return new self(
            $basePath ?? '',
            ConfigValidator::strings($config, 'http.trusted_proxies'),
            ConfigValidator::strings($config, 'http.trusted_hosts'),
            $requestId ?? true,
        );
    }
}
