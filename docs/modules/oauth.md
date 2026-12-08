# OAuth2, 2FA e Passkeys

O módulo `NeoFramework\OAuth` reúne autenticação **OAuth2 / OpenID Connect** com PKCE (`S256`) e store de state stateless, **2FA** (TOTP RFC 6238 e códigos de recuperação) e **Passkeys / WebAuthn**.

## Instalação

```bash
composer require neoframework/oauth
```

O Composer verifica automaticamente a extensão PHP `ext-openssl` e instala `guzzlehttp/guzzle` e `guzzlehttp/psr7` para comunicação PSR-18 / PSR-7.

## OAuth2 / OIDC com PKCE e `StatelessJwtStateStore`

O fluxo OAuth2/OIDC utiliza PKCE (`S256`) habilitado por padrão em `OAuthConfig` e validação CSRF via `StateStoreInterface`. Com `StatelessJwtStateStore`, o parâmetro `state` é um JWT assinado de curta duração que transporta `codeVerifier` e `nonce` sem depender de sessão no servidor:

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Auth\JwtService;
use NeoFramework\OAuth\{OAuthConfig, OAuthManager};
use NeoFramework\OAuth\Providers\{GitHubProvider, GoogleProvider};
use NeoFramework\OAuth\State\StatelessJwtStateStore;

$stateStore = new StatelessJwtStateStore(
    new JwtService(secret: 'chave-secreta-com-pelo-menos-32-bytes-de-entropia')
);

$oauth = new OAuthManager([
    'google' => new GoogleProvider(
        config: new OAuthConfig(
            clientId: $googleClientId,
            clientSecret: $googleClientSecret,
            redirectUri: 'https://app.example.com/auth/google/callback',
        ),
        stateStore: $stateStore,
    ),
    'github' => new GitHubProvider(
        config: new OAuthConfig(
            clientId: $githubClientId,
            clientSecret: $githubClientSecret,
            redirectUri: 'https://app.example.com/auth/github/callback',
        ),
        stateStore: $stateStore,
    ),
]);

// 1. Gerar URL de autorização (inclui code_challenge=S256 e state JWT)
$auth = $oauth->driver('google')->authorizationRequest();
// Redirecione o usuário para $auth->url

// 2. No callback: validar state, trocar o código e obter OAuthUser normalizado
$user = $oauth->driver('google')->userFromCallback(
    code: $query['code'],
    state: $query['state'],
);
```

`OAuthUser` padroniza `$id`, `$email`, `$name`, `$nickname`, `$avatar`, `$emailVerified`, `$accessToken`, `$refreshToken`, `$expiresIn`, `$idToken` e `$raw`. Também está disponível `refreshToken(string $refreshToken): array` em todos os providers.

### Providers incluídos

| Provider | Driver (`name()`) | Escopos padrão | Observações |
|---|---|---|---|
| `GoogleProvider` | `'google'` | `openid`, `email`, `profile` | Usa `userinfo` OIDC e claims do `id_token` |
| `GitHubProvider` | `'github'` | `read:user`, `user:email` | Faz fallback automático em `/user/emails` priorizando e-mail primário verificado |
| `MicrosoftProvider` | `'microsoft'` | `openid`, `profile`, `email` | Aceita `$tenant` no construtor ou `$config->extra['tenant']` (padrão `'common'`) |
| `AppleProvider` | `'apple'` | `openid`, `name`, `email` | Extrai `sub` e `email` diretamente do `id_token` JWT |
| `DiscordProvider` | `'discord'` | `identify`, `email` | Monta URL de avatar no CDN do Discord (incluindo GIFs animados `a_*`) |
| `GenericOidcProvider` | `'oidc'` (configurável) | `openid`, `profile`, `email` | Discovery `.well-known/openid-configuration` via `issuer` / `discovery_url` ou endpoints explícitos |

> [!TIP]
> Para ambientes multi-worker ou stateless (como FrankenPHP, RoadRunner e Swoole), prefira `StatelessJwtStateStore` (ou `StatelessJwtStateStore::fromSecret(...)`) em vez de `InMemoryStateStore`, que mantém o state apenas na memória do processo atual.

### Testes com `FakeOAuthProvider`

```php
<?php
declare(strict_types=1);

use NeoFramework\OAuth\OAuthUser;
use NeoFramework\OAuth\Testing\FakeOAuthProvider;

$fake = (new FakeOAuthProvider('google'))
    ->mapCodeToUser('auth-code-123', new OAuthUser(
        id: '1001',
        email: 'ana@example.com',
        name: 'Ana Silva',
        nickname: 'ana',
        avatar: null,
        emailVerified: true,
        accessToken: 'fake-access-token',
    ));

$auth = $fake->authorizationRequest();
$user = $fake->userFromCallback('auth-code-123', $auth->state);

$fake->assertCallbackCount(1);
```

## 2FA: TOTP (RFC 6238) e `RecoveryCodes`

```php
<?php
declare(strict_types=1);

use NeoFramework\OAuth\TwoFactor\{RecoveryCodes, TotpService};

$totp = new TotpService(digits: 6, period: 30, algorithm: 'sha1');
$secret = $totp->generateSecret(); // Base32 (RFC 4648)
$otpAuthUri = $totp->provisioningUri($secret, 'usuario@example.com', 'MinhaApp');

// Verifica com janela padrão de +/- 1 passo (30s) em tempo constante
$valido = $totp->verify($secret, $codigoDigitado, window: 1);

// Códigos de recuperação de uso único
$recovery = new RecoveryCodes(segments: 2, segmentLength: 5, hmacSecret: $hmacKey);
$codigos = $recovery->generate(count: 8);
$hashes = array_map($recovery->hash(...), $codigos);

// Consome um código válido (ignora hífens/espaços/caixa) e devolve a lista restante, ou null
$hashesRestantes = $recovery->consume($codigoInformado, $hashes);
```

Quando `$hmacSecret` é `null` (padrão), `RecoveryCodes` usa `password_hash(..., PASSWORD_DEFAULT)`; ao informar `$hmacSecret`, usa `hash_hmac('sha256', ...)` para verificação determinística mais rápida.

## Passkeys / WebAuthn (`WebAuthnService`)

`WebAuthnService` gerencia registro e autenticação FIDO2/Passkeys com verificação ECDSA (`-7`, `-35`, `-36`) e RSA (`-257`, `-258`, `-259`) via `ext-openssl`, validação de origem, `rpIdHash`, flags UP/UV e detecção de autenticador clonado por incremento de `signCount`:

```php
<?php
declare(strict_types=1);

use NeoFramework\OAuth\WebAuthn\{InMemoryWebAuthnStore, WebAuthnService};

$webauthn = new WebAuthnService(
    rpId: 'app.example.com',
    rpName: 'MinhaApp',
    origin: 'https://app.example.com',
    store: new InMemoryWebAuthnStore(), // implemente WebAuthnCredentialStoreInterface em produção
    challengeTtlSeconds: 300,
    requireUserVerification: false,
);

// 1. Registro de passkey (envie $regChallenge->options para navigator.credentials.create())
$regChallenge = $webauthn->beginRegistration(
    userId: 'user-42',
    username: 'maria@example.com',
    displayName: 'Maria Silva',
);
$credential = $webauthn->finishRegistration(
    expected: $regChallenge,
    clientDataJsonB64u: $payload['clientDataJSON'],
    authenticatorDataB64u: $payload['authenticatorData'],
    publicKeyPem: $payload['publicKeyPem'],
    credentialIdB64u: $payload['credentialId'],
);

// 2. Autenticação (envie $authChallenge->options para navigator.credentials.get())
$authChallenge = $webauthn->beginAuthentication('user-42');
$authenticated = $webauthn->finishAuthentication(
    expected: $authChallenge,
    credentialIdB64u: $assertion['credentialId'],
    clientDataJsonB64u: $assertion['clientDataJSON'],
    authenticatorDataB64u: $assertion['authenticatorData'],
    signatureB64u: $assertion['signature'],
);
```

Falhas de validação lançam `OAuthException`, `InvalidStateException` ou `WebAuthnException`. Veja também [Autenticação e autorização](/reference/auth) e [Testes e fakes](/operations/testing).
