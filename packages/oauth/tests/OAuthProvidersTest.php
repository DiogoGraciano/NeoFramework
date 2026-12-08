<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Tests;

use GuzzleHttp\Psr7\Response;
use NeoFramework\Core\Auth\JwtService;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\OAuth\Exceptions\InvalidStateException;
use NeoFramework\OAuth\Exceptions\OAuthException;
use NeoFramework\OAuth\OAuthConfig;
use NeoFramework\OAuth\OAuthManager;
use NeoFramework\OAuth\OAuthUser;
use NeoFramework\OAuth\Pkce;
use NeoFramework\OAuth\Providers\AppleProvider;
use NeoFramework\OAuth\Providers\DiscordProvider;
use NeoFramework\OAuth\Providers\GenericOidcProvider;
use NeoFramework\OAuth\Providers\GitHubProvider;
use NeoFramework\OAuth\Providers\GoogleProvider;
use NeoFramework\OAuth\Providers\MicrosoftProvider;
use NeoFramework\OAuth\State\InMemoryStateStore;
use NeoFramework\OAuth\State\StatelessJwtStateStore;
use NeoFramework\OAuth\Testing\FakeOAuthProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

final class StubPsr18Client implements ClientInterface
{
    /** @var list<RequestInterface> */
    public array $requests = [];

    /** @var callable(RequestInterface): ResponseInterface */
    private $handler;

    /**
     * @param callable(RequestInterface): ResponseInterface $handler
     */
    public function __construct(callable $handler)
    {
        $this->handler = $handler;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        return ($this->handler)($request);
    }
}

final class OAuthProvidersTest extends TestCase
{
    private const JWT_SECRET = '0123456789abcdef0123456789abcdef';

    public function testPkceRfc7636VectorAndVerifierBounds(): void
    {
        // RFC 7636 Appendix B test vector
        $verifier = 'dBjftJeZ4CVP-mB92K27uhbUJU1p1r_wW1gFWFOEjXk';
        self::assertSame('E9Melhoa2OwvFrEMTJguCHaoeK1t8URWbuGJSstw-cM', Pkce::challengeS256($verifier));

        $generated = Pkce::generateVerifier(64);
        self::assertSame(64, strlen($generated));
        self::assertMatchesRegularExpression('/^[A-Za-z0-9\-._~]{64}$/', $generated);
    }

    public function testStatelessJwtStateStoreRoundTripTamperedAndExpired(): void
    {
        $clock = new FakeClock(1_000_000);
        $jwt = new JwtService(self::JWT_SECRET, clock: $clock);
        $store = new StatelessJwtStateStore($jwt);

        $token = $store->issue('raw-state-123', 'verifier-xyz', 'nonce-abc', ttlSeconds: 300);
        $consumed = $store->consume($token);

        self::assertSame('raw-state-123', $consumed['state']);
        self::assertSame('verifier-xyz', $consumed['codeVerifier']);
        self::assertSame('nonce-abc', $consumed['nonce']);

        // Tampered signature must fail
        $tampered = substr($token, 0, -4) . 'AAAA';
        try {
            $store->consume($tampered);
            self::fail('Expected InvalidStateException for tampered JWT state.');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }

        // Cross-purpose JWT signed with the same secret must also be rejected
        $foreignJwt = $jwt->encode('raw-state-123', 300);
        try {
            $store->consume($foreignJwt);
            self::fail('Expected InvalidStateException for non-oauth_state JWT.');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }

        // Expired token must fail
        $clock->advance(300);
        $this->expectException(InvalidStateException::class);
        $store->consume($token);
    }

    public function testInMemoryStateStoreSingleUseReplayProtectionAndExpiration(): void
    {
        $clock = new FakeClock(5_000);
        $store = new InMemoryStateStore($clock);

        $state = $store->issue('state-1', 'cv-1', 'nonce-1', ttlSeconds: 60);
        $first = $store->consume($state);
        self::assertSame('state-1', $first['state']);
        self::assertSame('cv-1', $first['codeVerifier']);
        self::assertSame('nonce-1', $first['nonce']);

        // Replay must fail
        try {
            $store->consume($state);
            self::fail('Expected InvalidStateException on state replay.');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }

        // Expiration must fail
        $expiring = $store->issue('state-2', null, null, ttlSeconds: 10);
        $clock->advance(10);
        $this->expectException(InvalidStateException::class);
        $store->consume($expiring);
    }

    public function testGoogleProviderAuthorizationCallbackAndRefresh(): void
    {
        $clock = new FakeClock(10_000);
        $stateStore = new StatelessJwtStateStore(new JwtService(self::JWT_SECRET, clock: $clock));

        $http = new StubPsr18Client(static function (RequestInterface $request): ResponseInterface {
            $uri = (string) $request->getUri();

            if ($uri === 'https://oauth2.googleapis.com/token') {
                parse_str((string) $request->getBody(), $form);

                if (($form['grant_type'] ?? null) === 'refresh_token') {
                    return self::jsonResponse([
                        'access_token' => 'google-refreshed-access',
                        'expires_in' => 3599,
                        'token_type' => 'Bearer',
                    ]);
                }

                return self::jsonResponse([
                    'access_token' => 'google-access',
                    'refresh_token' => 'google-refresh',
                    'expires_in' => 3600,
                    'id_token' => 'hdr.' . self::b64u(json_encode(['sub' => 'g-1', 'email' => 'ana@gmail.com'], JSON_THROW_ON_ERROR)) . '.sig',
                ]);
            }

            if ($uri === 'https://openidconnect.googleapis.com/v1/userinfo') {
                return self::jsonResponse([
                    'sub' => 'g-1',
                    'email' => 'ana@gmail.com',
                    'email_verified' => true,
                    'name' => 'Ana Costa',
                    'given_name' => 'Ana',
                    'picture' => 'https://lh3.googleusercontent.com/a/photo',
                ]);
            }

            return new Response(404);
        });

        $provider = new GoogleProvider(
            new OAuthConfig('client-g', 'secret-g', 'https://app.test/cb'),
            $http,
            $stateStore,
        );

        self::assertSame('google', $provider->name());

        $auth = $provider->authorizationRequest(['prompt' => 'select_account']);
        parse_str((string) parse_url($auth->url, PHP_URL_QUERY), $query);

        self::assertSame('code', $query['response_type']);
        self::assertSame('client-g', $query['client_id']);
        self::assertSame($auth->state, $query['state']);
        self::assertSame('S256', $query['code_challenge_method']);
        self::assertNotNull($auth->codeVerifier);
        self::assertSame(Pkce::challengeS256($auth->codeVerifier), $query['code_challenge']);
        self::assertSame('select_account', $query['prompt']);

        $user = $provider->userFromCallback('auth-code-1', $auth->state, $auth->state);
        self::assertSame('g-1', $user->id);
        self::assertSame('ana@gmail.com', $user->email);
        self::assertSame('Ana Costa', $user->name);
        self::assertSame('Ana', $user->nickname);
        self::assertSame('https://lh3.googleusercontent.com/a/photo', $user->avatar);
        self::assertTrue($user->emailVerified);
        self::assertSame('google-access', $user->accessToken);
        self::assertSame('google-refresh', $user->refreshToken);
        self::assertSame(3600, $user->expiresIn);

        parse_str((string) $http->requests[0]->getBody(), $tokenForm);
        self::assertSame($auth->codeVerifier, $tokenForm['code_verifier']);

        $refreshed = $provider->refreshToken('google-refresh');
        self::assertSame('google-refreshed-access', $refreshed['access_token']);
    }

    public function testGitHubProviderUserEmailsFallbackWhenEmailIsNull(): void
    {
        $http = new StubPsr18Client(static function (RequestInterface $request): ResponseInterface {
            return match ((string) $request->getUri()) {
                'https://github.com/login/oauth/access_token' => self::jsonResponse([
                    'access_token' => 'gh-token-1',
                    'token_type' => 'bearer',
                ]),
                'https://api.github.com/user' => self::jsonResponse([
                    'id' => 987654,
                    'login' => 'diogog',
                    'name' => 'Diogo',
                    'email' => null,
                    'avatar_url' => 'https://avatars.githubusercontent.com/u/987654',
                ]),
                'https://api.github.com/user/emails' => self::jsonResponse([
                    ['email' => 'secondary@example.com', 'primary' => false, 'verified' => true],
                    ['email' => 'primary@example.com', 'primary' => true, 'verified' => true],
                ]),
                default => new Response(404),
            };
        });

        $provider = new GitHubProvider(
            new OAuthConfig('gh-id', 'gh-secret', 'https://app.test/gh'),
            $http,
        );

        self::assertSame('github', $provider->name());
        $auth = $provider->authorizationRequest();
        $user = $provider->userFromCallback('gh-code', $auth->state);

        self::assertSame('987654', $user->id);
        self::assertSame('primary@example.com', $user->email);
        self::assertSame('Diogo', $user->name);
        self::assertSame('diogog', $user->nickname);
        self::assertTrue($user->emailVerified);
        self::assertCount(3, $http->requests);
    }

    public function testMicrosoftProviderSupportsDefaultAndCustomTenant(): void
    {
        $defaultProvider = new MicrosoftProvider(new OAuthConfig('ms-id', 'ms-secret', 'https://app.test/ms'));
        self::assertSame('microsoft', $defaultProvider->name());
        self::assertSame('common', $defaultProvider->tenant());
        self::assertStringContainsString('https://login.microsoftonline.com/common/oauth2/v2.0/authorize', $defaultProvider->authorizationRequest()->url);

        $http = new StubPsr18Client(static function (RequestInterface $request): ResponseInterface {
            return match ((string) $request->getUri()) {
                'https://login.microsoftonline.com/contoso-tenant/oauth2/v2.0/token' => self::jsonResponse([
                    'access_token' => 'ms-access',
                    'expires_in' => 3600,
                ]),
                'https://graph.microsoft.com/oidc/userinfo' => self::jsonResponse([
                    'sub' => 'ms-sub-9',
                    'email' => 'joao@contoso.com',
                    'email_verified' => true,
                    'name' => 'João Silva',
                    'preferred_username' => 'joao',
                ]),
                default => new Response(404),
            };
        });

        $tenantProvider = new MicrosoftProvider(
            new OAuthConfig('ms-id', 'ms-secret', 'https://app.test/ms', extra: ['tenant' => 'contoso-tenant']),
            $http,
        );

        $auth = $tenantProvider->authorizationRequest();
        self::assertStringContainsString('/contoso-tenant/oauth2/v2.0/authorize', $auth->url);

        $user = $tenantProvider->userFromCallback('ms-code', $auth->state);
        self::assertSame('ms-sub-9', $user->id);
        self::assertSame('joao@contoso.com', $user->email);
        self::assertSame('João Silva', $user->name);
        self::assertTrue($user->emailVerified);
    }

    public function testAppleProviderDecodesIdTokenClaimsAndRejectsNonceMismatch(): void
    {
        $capturedNonce = null;
        $http = new StubPsr18Client(static function (RequestInterface $request) use (&$capturedNonce): ResponseInterface {
            if ((string) $request->getUri() === 'https://appleid.apple.com/auth/token') {
                $idTokenPayload = [
                    'iss' => 'https://appleid.apple.com',
                    'sub' => '001234.abcdef.5678',
                    'email' => 'maria@privaterelay.appleid.com',
                    'email_verified' => 'true',
                    'nonce' => $capturedNonce,
                ];

                return self::jsonResponse([
                    'access_token' => 'apple-access',
                    'refresh_token' => 'apple-refresh',
                    'expires_in' => 3600,
                    'id_token' => 'eyJhbGciOiJSUzI1NiJ9.' . self::b64u(json_encode($idTokenPayload, JSON_THROW_ON_ERROR)) . '.sig',
                ]);
            }

            return new Response(404);
        });

        $provider = new AppleProvider(
            new OAuthConfig('com.example.app', 'apple-secret', 'https://app.test/apple'),
            $http,
        );

        self::assertSame('apple', $provider->name());
        $auth = $provider->authorizationRequest();
        $capturedNonce = $auth->nonce;

        $user = $provider->userFromCallback('apple-code', $auth->state);
        self::assertSame('001234.abcdef.5678', $user->id);
        self::assertSame('maria@privaterelay.appleid.com', $user->email);
        self::assertTrue($user->emailVerified);
        self::assertCount(1, $http->requests);

        // Nonce mismatch must be rejected
        $auth2 = $provider->authorizationRequest();
        $capturedNonce = 'wrong-nonce';
        $this->expectException(InvalidStateException::class);
        $provider->userFromCallback('apple-code-2', $auth2->state);
    }

    public function testDiscordProviderProfileAndAvatarNormalization(): void
    {
        $http = new StubPsr18Client(static function (RequestInterface $request): ResponseInterface {
            return match ((string) $request->getUri()) {
                'https://discord.com/api/oauth2/token' => self::jsonResponse([
                    'access_token' => 'dc-access',
                    'expires_in' => 604800,
                ]),
                'https://discord.com/api/users/@me' => self::jsonResponse([
                    'id' => '80351110224678912',
                    'username' => 'nelly',
                    'global_name' => 'Nelly',
                    'email' => 'nelly@discord.com',
                    'verified' => true,
                    'avatar' => 'a_8342729096ea3675442027381ff50dfe',
                ]),
                default => new Response(404),
            };
        });

        $provider = new DiscordProvider(
            new OAuthConfig('dc-id', 'dc-secret', 'https://app.test/discord'),
            $http,
        );

        self::assertSame('discord', $provider->name());
        $auth = $provider->authorizationRequest();
        $user = $provider->userFromCallback('dc-code', $auth->state);

        self::assertSame('80351110224678912', $user->id);
        self::assertSame('Nelly', $user->name);
        self::assertSame('nelly', $user->nickname);
        self::assertSame('nelly@discord.com', $user->email);
        self::assertTrue($user->emailVerified);
        self::assertSame('https://cdn.discordapp.com/avatars/80351110224678912/a_8342729096ea3675442027381ff50dfe.gif', $user->avatar);
    }

    public function testGenericOidcProviderDiscoveryCachingAndExplicitEndpoints(): void
    {
        $discoveryHits = 0;
        $http = new StubPsr18Client(static function (RequestInterface $request) use (&$discoveryHits): ResponseInterface {
            $uri = (string) $request->getUri();

            if ($uri === 'https://idp.example.com/.well-known/openid-configuration') {
                $discoveryHits++;

                return self::jsonResponse([
                    'issuer' => 'https://idp.example.com',
                    'authorization_endpoint' => 'https://idp.example.com/oauth2/authorize',
                    'token_endpoint' => 'https://idp.example.com/oauth2/token',
                    'userinfo_endpoint' => 'https://idp.example.com/oauth2/userinfo',
                ]);
            }

            if ($uri === 'https://idp.example.com/oauth2/token') {
                return self::jsonResponse([
                    'access_token' => 'oidc-access',
                    'id_token' => 'hdr.' . self::b64u(json_encode(['sub' => 'oidc-user-7'], JSON_THROW_ON_ERROR)) . '.sig',
                ]);
            }

            if ($uri === 'https://idp.example.com/oauth2/userinfo') {
                return self::jsonResponse([
                    'sub' => 'oidc-user-7',
                    'email' => 'oidc@example.com',
                    'email_verified' => true,
                    'preferred_username' => 'oidcuser',
                    'name' => 'OIDC User',
                ]);
            }

            return new Response(404);
        });

        $provider = new GenericOidcProvider(
            new OAuthConfig(
                clientId: 'oidc-client',
                clientSecret: 'oidc-secret',
                redirectUri: 'https://app.test/oidc',
                extra: ['issuer' => 'https://idp.example.com', 'name' => 'keycloak'],
            ),
            $http,
        );

        self::assertSame('keycloak', $provider->name());

        $auth1 = $provider->authorizationRequest();
        $auth2 = $provider->authorizationRequest();
        self::assertStringStartsWith('https://idp.example.com/oauth2/authorize?', $auth1->url);
        self::assertStringStartsWith('https://idp.example.com/oauth2/authorize?', $auth2->url);

        $user = $provider->userFromCallback('oidc-code', $auth1->state);
        self::assertSame('oidc-user-7', $user->id);
        self::assertSame('oidc@example.com', $user->email);
        self::assertSame('oidcuser', $user->nickname);
        self::assertTrue($user->emailVerified);
        // Discovery must have been requested only once and cached in the instance
        self::assertSame(1, $discoveryHits);

        // Explicit endpoints mode without discovery
        $explicitHttp = new StubPsr18Client(static function (RequestInterface $request): ResponseInterface {
            return match ((string) $request->getUri()) {
                'https://custom.idp/token' => self::jsonResponse([
                    'access_token' => 'exp-access',
                    'id_token' => 'hdr.' . self::b64u(json_encode(['sub' => 'exp-42', 'email' => 'exp@example.com', 'email_verified' => true], JSON_THROW_ON_ERROR)) . '.sig',
                ]),
                default => new Response(404),
            };
        });

        $explicit = new GenericOidcProvider(
            new OAuthConfig(
                clientId: 'c1',
                clientSecret: 's1',
                redirectUri: 'https://app.test/cb',
                extra: [
                    'authorization_endpoint' => 'https://custom.idp/auth',
                    'token_endpoint' => 'https://custom.idp/token',
                ],
            ),
            $explicitHttp,
        );

        self::assertSame('oidc', $explicit->name());
        $expAuth = $explicit->authorizationRequest();
        self::assertStringStartsWith('https://custom.idp/auth?', $expAuth->url);
        $expUser = $explicit->userFromCallback('exp-code', $expAuth->state);
        self::assertSame('exp-42', $expUser->id);
        self::assertSame('exp@example.com', $expUser->email);
        self::assertCount(1, $explicitHttp->requests);
    }

    public function testOAuthManagerAndFakeOAuthProviderAndExpectedStateTokenMismatch(): void
    {
        $customUser = new OAuthUser(
            id: 'u-99',
            email: 'fake@neo.test',
            name: 'Fake User',
            nickname: 'fakeuser',
            avatar: null,
            emailVerified: true,
            accessToken: 'tok-99',
        );

        $fake = (new FakeOAuthProvider('custom-fake'))
            ->mapCodeToUser('code-99', $customUser);

        $manager = new OAuthManager([
            'google' => static fn (): GoogleProvider => new GoogleProvider(new OAuthConfig('cid', 'sec', 'https://app.test/cb')),
        ]);
        $manager->registerProvider($fake);

        self::assertTrue($manager->has('google'));
        self::assertTrue($manager->has('custom-fake'));
        self::assertSame(['custom-fake', 'google'], $manager->names());
        self::assertSame('google', $manager->driver('google')->name());
        self::assertSame($fake, $manager->driver('custom-fake'));

        $auth = $fake->authorizationRequest();
        $resolved = $fake->userFromCallback('code-99', $auth->state, $auth->state);
        self::assertSame('u-99', $resolved->id);
        $fake->assertCallbackCount(1);

        $refreshed = $fake->refreshToken('r-1');
        self::assertSame('fake-refreshed-r-1', $refreshed['access_token']);

        // Mismatched expectedStateToken must throw InvalidStateException
        $auth2 = $fake->authorizationRequest();
        try {
            $fake->userFromCallback('code-99', $auth2->state, 'different-expected-state');
            self::fail('Expected InvalidStateException when expectedStateToken does not match.');
        } catch (InvalidStateException) {
            self::addToAssertionCount(1);
        }

        // Unknown driver throws OAuthException
        $this->expectException(OAuthException::class);
        $manager->driver('unknown-driver');
    }

    public function testPkceDisabledAndProviderHttpErrorHandling(): void
    {
        $http = new StubPsr18Client(static function (RequestInterface $request): ResponseInterface {
            return match ((string) $request->getUri()) {
                'https://oauth2.googleapis.com/token' => self::jsonResponse([
                    'error' => 'invalid_grant',
                    'error_description' => 'Malformed auth code.',
                ], 400),
                default => new Response(404),
            };
        });

        $provider = new GoogleProvider(
            new OAuthConfig('cid', 'sec', 'https://app.test/cb', pkce: false),
            $http,
            StatelessJwtStateStore::fromSecret(self::JWT_SECRET),
        );

        $auth = $provider->authorizationRequest();
        self::assertNull($auth->codeVerifier);
        self::assertStringNotContainsString('code_challenge', $auth->url);

        $this->expectException(OAuthException::class);
        $this->expectExceptionMessage('Malformed auth code.');
        $provider->userFromCallback('bad-code', $auth->state);
    }

    /**
     * @param array<mixed> $data
     */
    private static function jsonResponse(array $data, int $status = 200): ResponseInterface
    {
        return new Response(
            $status,
            ['Content-Type' => 'application/json'],
            json_encode($data, JSON_THROW_ON_ERROR),
        );
    }

    private static function b64u(string $data): string
    {
        return rtrim(strtr(base64_encode($data), '+/', '-_'), '=');
    }
}
