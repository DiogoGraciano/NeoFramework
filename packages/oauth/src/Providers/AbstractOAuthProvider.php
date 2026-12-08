<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Providers;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use JsonException;
use NeoFramework\OAuth\Exceptions\InvalidStateException;
use NeoFramework\OAuth\Exceptions\OAuthException;
use NeoFramework\OAuth\OAuthAuthorizationRequest;
use NeoFramework\OAuth\OAuthConfig;
use NeoFramework\OAuth\OAuthProviderInterface;
use NeoFramework\OAuth\OAuthUser;
use NeoFramework\OAuth\Pkce;
use NeoFramework\OAuth\State\InMemoryStateStore;
use NeoFramework\OAuth\StateStoreInterface;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;

/** Base compartilhada para providers OAuth2 e OpenID Connect sobre transporte PSR-18. */
abstract class AbstractOAuthProvider implements OAuthProviderInterface
{
    protected readonly ClientInterface $httpClient;

    protected readonly StateStoreInterface $stateStore;

    public function __construct(
        protected readonly OAuthConfig $config,
        ?ClientInterface $httpClient = null,
        ?StateStoreInterface $stateStore = null,
    ) {
        $this->httpClient = $httpClient ?? new Client();
        $this->stateStore = $stateStore ?? new InMemoryStateStore();
    }

    public function authorizationRequest(array $extraParams = []): OAuthAuthorizationRequest
    {
        $rawState = self::randomToken(32);
        $codeVerifier = $this->config->pkce ? Pkce::generateVerifier() : null;
        $codeChallenge = $codeVerifier !== null ? Pkce::challengeS256($codeVerifier) : null;
        $nonce = $this->usesNonce() ? self::randomToken(32) : null;

        $stateToken = $this->stateStore->issue(
            state: $rawState,
            codeVerifier: $codeVerifier,
            nonce: $nonce,
            ttlSeconds: $this->stateTtlSeconds(),
        );

        $params = array_merge($this->defaultAuthParams(), $extraParams, [
            'response_type' => 'code',
            'client_id' => $this->config->clientId,
            'redirect_uri' => $this->config->redirectUri,
            'state' => $stateToken,
        ]);

        $scopes = $this->resolvedScopes();
        if ($scopes !== []) {
            $params['scope'] = implode($this->scopeSeparator(), $scopes);
        }

        if ($codeChallenge !== null) {
            $params['code_challenge'] = $codeChallenge;
            $params['code_challenge_method'] = 'S256';
        }

        if ($nonce !== null) {
            $params['nonce'] = $nonce;
        }

        $authUrl = $this->authorizationUrl();
        $separator = str_contains($authUrl, '?') ? '&' : '?';
        $url = $authUrl . $separator . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return new OAuthAuthorizationRequest(
            url: $url,
            state: $stateToken,
            codeVerifier: $codeVerifier,
            nonce: $nonce,
        );
    }

    public function userFromCallback(
        string $code,
        string $state,
        ?string $expectedStateToken = null,
    ): OAuthUser {
        if ($code === '') {
            throw new OAuthException('OAuth authorization code cannot be empty.');
        }

        if ($state === '') {
            throw new InvalidStateException('OAuth state cannot be empty.');
        }

        if ($expectedStateToken !== null && ($expectedStateToken === '' || !hash_equals($expectedStateToken, $state))) {
            throw new InvalidStateException('OAuth state token mismatch.');
        }

        $stateData = $this->stateStore->consume($state);
        $tokens = $this->exchangeAuthorizationCode($code, $stateData['codeVerifier']);

        $idClaims = [];
        $idToken = $this->nullableString($tokens['id_token'] ?? null);
        if ($idToken !== null) {
            $idClaims = $this->decodeJwtClaims($idToken);
            $expectedNonce = $stateData['nonce'];

            if ($expectedNonce !== null && array_key_exists('nonce', $idClaims)) {
                $actualNonce = $idClaims['nonce'];
                if (!is_string($actualNonce) || $actualNonce === '' || !hash_equals($expectedNonce, $actualNonce)) {
                    throw new InvalidStateException('OIDC id_token nonce mismatch.');
                }
            }
        }

        $accessToken = $this->nullableString($tokens['access_token'] ?? null);
        if ($accessToken === null && $idToken === null) {
            throw new OAuthException('OAuth token response is missing access_token.');
        }

        $profile = $this->fetchUserProfile($accessToken ?? '', $tokens, $idClaims);

        return $this->mapUser($profile, $tokens, $idClaims);
    }

    public function refreshToken(#[\SensitiveParameter] string $refreshToken): array
    {
        if ($refreshToken === '') {
            throw new InvalidArgumentException('Refresh token cannot be empty.');
        }

        $params = [
            'grant_type' => 'refresh_token',
            'refresh_token' => $refreshToken,
            'client_id' => $this->config->clientId,
        ];

        if ($this->config->clientSecret !== '') {
            $params['client_secret'] = $this->config->clientSecret;
        }

        return $this->sendFormPost($this->tokenUrl(), $params);
    }

    abstract protected function authorizationUrl(): string;

    abstract protected function tokenUrl(): string;

    abstract protected function userInfoUrl(): ?string;

    /**
     * @return list<string>
     */
    abstract protected function defaultScopes(): array;

    /**
     * @param array<string, mixed> $raw
     * @param array<string, mixed> $tokens
     * @param array<string, mixed> $idTokenClaims
     */
    abstract protected function mapUser(array $raw, array $tokens, array $idTokenClaims): OAuthUser;

    /**
     * @return list<string>
     */
    protected function resolvedScopes(): array
    {
        return $this->config->scopes !== [] ? $this->config->scopes : $this->defaultScopes();
    }

    protected function usesNonce(): bool
    {
        return in_array('openid', $this->resolvedScopes(), true);
    }

    /**
     * @return array<string, mixed>
     */
    protected function defaultAuthParams(): array
    {
        return [];
    }

    protected function scopeSeparator(): string
    {
        return ' ';
    }

    protected function stateTtlSeconds(): int
    {
        return 600;
    }

    /**
     * @return array<string, string>
     */
    protected function userInfoHeaders(#[\SensitiveParameter] string $accessToken): array
    {
        return [
            'Authorization' => 'Bearer ' . $accessToken,
            'Accept' => 'application/json',
            'User-Agent' => 'NeoFramework-OAuth',
        ];
    }

    /**
     * @param array<string, mixed> $tokens
     * @param array<string, mixed> $idClaims
     *
     * @return array<string, mixed>
     */
    protected function fetchUserProfile(
        #[\SensitiveParameter] string $accessToken,
        array $tokens,
        array $idClaims,
    ): array {
        $userInfoUrl = $this->userInfoUrl();
        if ($userInfoUrl === null) {
            return $idClaims;
        }

        if ($accessToken === '') {
            throw new OAuthException('Cannot fetch user profile without an access_token.');
        }

        return $this->sendJsonGet($userInfoUrl, $this->userInfoHeaders($accessToken));
    }

    /**
     * @return array<string, mixed>
     */
    protected function exchangeAuthorizationCode(
        string $code,
        #[\SensitiveParameter] ?string $codeVerifier,
    ): array {
        $params = [
            'grant_type' => 'authorization_code',
            'code' => $code,
            'redirect_uri' => $this->config->redirectUri,
            'client_id' => $this->config->clientId,
        ];

        if ($this->config->clientSecret !== '') {
            $params['client_secret'] = $this->config->clientSecret;
        }

        if ($codeVerifier !== null) {
            $params['code_verifier'] = $codeVerifier;
        }

        return $this->sendFormPost($this->tokenUrl(), $params);
    }

    /**
     * @param array<string, string> $headers
     *
     * @return array<mixed>
     */
    protected function sendJsonGet(string $url, array $headers = []): array
    {
        $requestHeaders = array_merge([
            'Accept' => 'application/json',
            'User-Agent' => 'NeoFramework-OAuth',
        ], $headers);

        $request = new Request('GET', $url, $requestHeaders);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new OAuthException('OAuth HTTP request failed: ' . $e->getMessage(), 0, $e);
        }

        $body = (string) $response->getBody();
        if ($response->getStatusCode() >= 400) {
            throw new OAuthException(sprintf(
                'OAuth GET "%s" failed with status %d.',
                $url,
                $response->getStatusCode(),
            ));
        }

        try {
            $decoded = json_decode($body, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new OAuthException('Invalid JSON response from OAuth endpoint: ' . $e->getMessage(), 0, $e);
        }

        if (!is_array($decoded)) {
            throw new OAuthException('OAuth endpoint response must decode to an array.');
        }

        return $decoded;
    }

    /**
     * @param array<string, string> $params
     * @param array<string, string> $headers
     *
     * @return array<string, mixed>
     */
    protected function sendFormPost(string $url, array $params, array $headers = []): array
    {
        $requestHeaders = array_merge([
            'Accept' => 'application/json',
            'Content-Type' => 'application/x-www-form-urlencoded',
            'User-Agent' => 'NeoFramework-OAuth',
        ], $headers);

        $bodyPayload = http_build_query($params, '', '&', PHP_QUERY_RFC3986);
        $request = new Request('POST', $url, $requestHeaders, $bodyPayload);

        try {
            $response = $this->httpClient->sendRequest($request);
        } catch (ClientExceptionInterface $e) {
            throw new OAuthException('OAuth token request failed: ' . $e->getMessage(), 0, $e);
        }

        $body = (string) $response->getBody();
        $decoded = $this->decodeTokenPayload($body);

        if ($response->getStatusCode() >= 400) {
            $errorDetail = $this->nullableString($decoded['error_description'] ?? $decoded['error'] ?? null);
            $suffix = $errorDetail !== null ? ': ' . $errorDetail : '';

            throw new OAuthException(sprintf(
                'OAuth POST "%s" failed with status %d%s.',
                $url,
                $response->getStatusCode(),
                $suffix,
            ));
        }

        if (isset($decoded['error'])) {
            $errorDetail = $this->nullableString($decoded['error_description'] ?? $decoded['error'] ?? null) ?? 'unknown_error';

            throw new OAuthException('OAuth provider returned an error: ' . $errorDetail);
        }

        return $decoded;
    }

    /**
     * @return array<string, mixed>
     */
    protected function decodeJwtClaims(string $jwt): array
    {
        $segments = explode('.', $jwt);
        if (count($segments) !== 3 || $segments[1] === '') {
            throw new OAuthException('Malformed OIDC id_token structure.');
        }

        $decoded = self::base64UrlDecode($segments[1]);
        if ($decoded === null) {
            throw new OAuthException('Invalid base64url encoding in OIDC id_token payload.');
        }

        try {
            $claims = json_decode($decoded, true, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new OAuthException('Invalid JSON in OIDC id_token payload.', 0, $e);
        }

        if (!is_array($claims)) {
            throw new OAuthException('OIDC id_token payload must be a JSON object.');
        }

        return $claims;
    }

    protected function nullableString(mixed $value): ?string
    {
        return is_string($value) && $value !== '' ? $value : null;
    }

    protected function nullableInt(mixed $value): ?int
    {
        if (is_int($value)) {
            return $value;
        }

        if (is_numeric($value)) {
            return (int) $value;
        }

        return null;
    }

    protected function toBool(mixed $value): bool
    {
        return $value === true || $value === 1 || $value === '1' || $value === 'true';
    }

    protected function requireStringId(mixed $value): string
    {
        if (is_string($value) && $value !== '') {
            return $value;
        }

        if (is_int($value)) {
            return (string) $value;
        }

        throw new OAuthException('OAuth user profile is missing a valid identifier.');
    }

    /**
     * @return array<string, mixed>
     */
    private function decodeTokenPayload(string $body): array
    {
        $trimmed = trim($body);
        if ($trimmed === '') {
            return [];
        }

        try {
            $decoded = json_decode($trimmed, true, 32, JSON_THROW_ON_ERROR);
            if (is_array($decoded)) {
                return $decoded;
            }
        } catch (JsonException) {
            // Alguns endpoints OAuth2 legados respondem em application/x-www-form-urlencoded.
        }

        if (str_contains($trimmed, '=')) {
            $parsed = [];
            parse_str($trimmed, $parsed);
            if ($parsed !== []) {
                $normalized = [];
                foreach ($parsed as $key => $val) {
                    $normalized[(string) $key] = $val;
                }

                return $normalized;
            }
        }

        throw new OAuthException('Unable to decode OAuth token endpoint response.');
    }

    private static function randomToken(int $bytes): string
    {
        return rtrim(strtr(base64_encode(random_bytes($bytes)), '+/', '-_'), '=');
    }

    private static function base64UrlDecode(string $data): ?string
    {
        if (preg_match('/^[A-Za-z0-9_-]+$/D', $data) !== 1) {
            return null;
        }

        $remainder = strlen($data) % 4;
        if ($remainder === 1) {
            return null;
        }

        $padded = $remainder === 0 ? $data : $data . str_repeat('=', 4 - $remainder);
        $decoded = base64_decode(strtr($padded, '-_', '+/'), true);

        return $decoded === false ? null : $decoded;
    }
}
