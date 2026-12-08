<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Testing;

use InvalidArgumentException;
use NeoFramework\OAuth\Exceptions\InvalidStateException;
use NeoFramework\OAuth\OAuthAuthorizationRequest;
use NeoFramework\OAuth\OAuthProviderInterface;
use NeoFramework\OAuth\OAuthUser;
use NeoFramework\OAuth\Pkce;
use NeoFramework\OAuth\State\InMemoryStateStore;
use NeoFramework\OAuth\StateStoreInterface;
use PHPUnit\Framework\Assert;
use Throwable;

/** Provider OAuth2 em memória para testes determinísticos sem requisições HTTP externas. */
final class FakeOAuthProvider implements OAuthProviderInterface
{
    private readonly StateStoreInterface $stateStore;

    private ?OAuthUser $defaultUser = null;

    /** @var array<string, OAuthUser> */
    private array $usersByCode = [];

    private ?Throwable $exception = null;

    /** @var array<string, mixed>|null */
    private ?array $refreshResponse = null;

    /** @var list<array{code: string, state: string, codeVerifier: ?string}> */
    private array $recordedCallbacks = [];

    /** @var list<string> */
    private array $recordedRefreshes = [];

    public function __construct(
        private readonly string $providerName = 'fake',
        ?OAuthUser $defaultUser = null,
        ?StateStoreInterface $stateStore = null,
        private readonly string $authorizeUrl = 'https://fake.oauth.test/authorize',
        private readonly string $redirectUri = 'https://app.test/auth/callback',
    ) {
        if ($providerName === '') {
            throw new InvalidArgumentException('FakeOAuthProvider name cannot be empty.');
        }

        $this->defaultUser = $defaultUser;
        $this->stateStore = $stateStore ?? new InMemoryStateStore();
    }

    public function name(): string
    {
        return $this->providerName;
    }

    public function returningUser(OAuthUser $user): self
    {
        $this->defaultUser = $user;

        return $this;
    }

    public function mapCodeToUser(string $code, OAuthUser $user): self
    {
        $this->usersByCode[$code] = $user;

        return $this;
    }

    public function throwing(Throwable $exception): self
    {
        $this->exception = $exception;

        return $this;
    }

    /**
     * @param array<string, mixed> $response
     */
    public function withRefreshResponse(array $response): self
    {
        $this->refreshResponse = $response;

        return $this;
    }

    public function authorizationRequest(array $extraParams = []): OAuthAuthorizationRequest
    {
        $rawState = bin2hex(random_bytes(16));
        $verifier = Pkce::generateVerifier();
        $challenge = Pkce::challengeS256($verifier);
        $nonce = bin2hex(random_bytes(16));
        $stateToken = $this->stateStore->issue($rawState, $verifier, $nonce);

        $params = array_merge($extraParams, [
            'response_type' => 'code',
            'client_id' => 'fake-client',
            'redirect_uri' => $this->redirectUri,
            'state' => $stateToken,
            'code_challenge' => $challenge,
            'code_challenge_method' => 'S256',
            'nonce' => $nonce,
        ]);

        $url = $this->authorizeUrl . '?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986);

        return new OAuthAuthorizationRequest($url, $stateToken, $verifier, $nonce);
    }

    public function userFromCallback(
        string $code,
        string $state,
        ?string $expectedStateToken = null,
    ): OAuthUser {
        if ($expectedStateToken !== null && ($expectedStateToken === '' || !hash_equals($expectedStateToken, $state))) {
            throw new InvalidStateException('OAuth state token mismatch.');
        }

        $stateData = $this->stateStore->consume($state);

        $this->recordedCallbacks[] = [
            'code' => $code,
            'state' => $state,
            'codeVerifier' => $stateData['codeVerifier'],
        ];

        if ($this->exception !== null) {
            throw $this->exception;
        }

        if (isset($this->usersByCode[$code])) {
            return $this->usersByCode[$code];
        }

        if ($this->defaultUser !== null) {
            return $this->defaultUser;
        }

        return new OAuthUser(
            id: 'fake-' . $code,
            email: 'fake@example.test',
            name: 'Fake User',
            nickname: 'fake',
            avatar: null,
            emailVerified: true,
            accessToken: 'fake-token-' . $code,
        );
    }

    public function refreshToken(#[\SensitiveParameter] string $refreshToken): array
    {
        $this->recordedRefreshes[] = $refreshToken;

        if ($this->exception !== null) {
            throw $this->exception;
        }

        return $this->refreshResponse ?? [
            'access_token' => 'fake-refreshed-' . $refreshToken,
            'token_type' => 'Bearer',
            'expires_in' => 3600,
        ];
    }

    /**
     * @return list<array{code: string, state: string, codeVerifier: ?string}>
     */
    public function callbacks(): array
    {
        return $this->recordedCallbacks;
    }

    /**
     * @return list<string>
     */
    public function refreshes(): array
    {
        return $this->recordedRefreshes;
    }

    public function assertCallbackCount(int $expected): void
    {
        Assert::assertCount($expected, $this->recordedCallbacks);
    }
}
