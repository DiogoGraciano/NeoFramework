<?php
declare(strict_types=1);

namespace NeoFramework\Core\Config;

final readonly class AuthConfig
{
    private function __construct(
        public int $loginThrottleLimit,
        public int $loginThrottleWindow,
        public bool $jwtEnabled = false,
        public string $jwtSecret = '',
        public string $jwtAlgorithm = 'HS256',
        public ?string $jwtIssuer = null,
        public ?string $jwtAudience = null,
        public int $jwtTtl = 3600,
        public int $jwtLeeway = 0,
        public bool $jwtStateless = false,
        public string $tokensDriver = 'memory',
        public string $tokensTable = 'auth_access_tokens',
    ) {
    }

    public static function from(ConfigRepositoryInterface $c): self
    {
        $limit = ConfigValidator::int($c, 'auth.login_throttle.limit', 5);
        $window = ConfigValidator::int($c, 'auth.login_throttle.window', 900);

        if ($limit < 1) throw new ConfigurationException("Configuration key 'auth.login_throttle.limit' must be a positive integer.");
        if ($window < 1) throw new ConfigurationException("Configuration key 'auth.login_throttle.window' must be a positive integer.");

        $jwtEnabled = ConfigValidator::bool($c, 'auth.jwt.enabled', false);
        $jwtSecret = ConfigValidator::string($c, 'auth.jwt.secret', '');
        $jwtAlgorithm = strtoupper(trim(ConfigValidator::string($c, 'auth.jwt.algorithm', 'HS256')));
        $jwtIssuer = ConfigValidator::nullableString($c, 'auth.jwt.issuer');
        $jwtAudience = ConfigValidator::nullableString($c, 'auth.jwt.audience');
        $jwtTtl = ConfigValidator::int($c, 'auth.jwt.ttl', 3600);
        $jwtLeeway = ConfigValidator::int($c, 'auth.jwt.leeway', 0);
        $jwtStateless = ConfigValidator::bool($c, 'auth.jwt.stateless', false);

        if (!in_array($jwtAlgorithm, ['HS256', 'HS384', 'HS512'], true)) {
            throw new ConfigurationException("Configuration key 'auth.jwt.algorithm' must be one of HS256, HS384, HS512.");
        }
        if ($jwtTtl < 1) {
            throw new ConfigurationException("Configuration key 'auth.jwt.ttl' must be a positive integer.");
        }
        if ($jwtLeeway < 0) {
            throw new ConfigurationException("Configuration key 'auth.jwt.leeway' must be a non-negative integer.");
        }
        if ($jwtEnabled && strlen($jwtSecret) < 32) {
            throw new ConfigurationException("Configuration key 'auth.jwt.secret' must be at least 32 bytes when auth.jwt.enabled is true.");
        }

        $tokensDriver = strtolower(trim(ConfigValidator::string($c, 'auth.tokens.driver', 'memory')));
        if (!in_array($tokensDriver, ['memory', 'pdo'], true)) {
            throw new ConfigurationException("Configuration key 'auth.tokens.driver' must be 'memory' or 'pdo'.");
        }
        $tokensTable = ConfigValidator::string($c, 'auth.tokens.table', 'auth_access_tokens');
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $tokensTable) !== 1) {
            throw new ConfigurationException("Configuration key 'auth.tokens.table' must be a valid SQL table identifier.");
        }

        return new self(
            loginThrottleLimit: $limit,
            loginThrottleWindow: $window,
            jwtEnabled: $jwtEnabled,
            jwtSecret: $jwtSecret,
            jwtAlgorithm: $jwtAlgorithm,
            jwtIssuer: $jwtIssuer,
            jwtAudience: $jwtAudience,
            jwtTtl: $jwtTtl,
            jwtLeeway: $jwtLeeway,
            jwtStateless: $jwtStateless,
            tokensDriver: $tokensDriver,
            tokensTable: $tokensTable,
        );
    }
}
