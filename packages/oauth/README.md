# NeoFramework OAuth

Pacote opcional de autenticação OAuth2/OIDC com PKCE, 2FA (TOTP e códigos de recuperação) e Passkeys/WebAuthn para o NeoFramework Core.

```bash
composer require neoframework/oauth
```

O Composer verifica automaticamente a extensão PHP `ext-openssl` e os pacotes PSR-18 / PSR-7 necessários.

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## OAuth2 / OIDC com PKCE e `StatelessJwtStateStore`

O fluxo OAuth2/OIDC utiliza PKCE (`S256`) habilitado por padrão, proteção contra CSRF via `StateStoreInterface` e clientes PSR-18 (`Psr\Http\Client\ClientInterface`). Com `StatelessJwtStateStore`, o próprio parâmetro `state` é um JWT assinado de curta duração que transporta `codeVerifier` e `nonce` sem depender de sessão no servidor.

```php
use NeoFramework\Core\Auth\JwtService;
use NeoFramework\OAuth\OAuthConfig;
use NeoFramework\OAuth\OAuthManager;
use NeoFramework\OAuth\Providers\GitHubProvider;
use NeoFramework\OAuth\Providers\GoogleProvider;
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

// 1. Gerar URL de autorização (inclui PKCE code_challenge=S256 e state JWT)
$auth = $oauth->driver('google')->authorizationRequest();

// 2. No callback: validar state, trocar o código por tokens e normalizar o perfil
$user = $oauth->driver('google')->userFromCallback(
    code: $query['code'],
    state: $query['state'],
);
```

Providers disponíveis: `GoogleProvider`, `GitHubProvider` (com fallback para `/user/emails`), `MicrosoftProvider` (com tenant configurável, padrão `'common'`), `AppleProvider` (leitura de claims do `id_token`), `DiscordProvider` e `GenericOidcProvider` (com discovery `.well-known/openid-configuration` e cache em instância).

Para testes determinísticos sem rede, utilize `FakeOAuthProvider`.

## 2FA: TOTP (RFC 6238) e `RecoveryCodes`

```php
use NeoFramework\OAuth\TwoFactor\RecoveryCodes;
use NeoFramework\OAuth\TwoFactor\TotpService;

$totp = new TotpService();
$secret = $totp->generateSecret();
$otpAuthUri = $totp->provisioningUri($secret, 'usuario@example.com', 'MinhaApp');

// Valida com janela padrão de +/- 1 passo (30s) em tempo constante
$valido = $totp->verify($secret, $codigoDigitado, window: 1);

// Códigos de recuperação de uso único
$recovery = new RecoveryCodes();
$codigos = $recovery->generate(count: 8);
$hashes = array_map($recovery->hash(...), $codigos);

// Consome um código válido e retorna a lista atualizada (ou null se inválido)
$hashesRestantes = $recovery->consume($codigoInformado, $hashes);
```

## Passkeys / WebAuthn

```php
use NeoFramework\OAuth\WebAuthn\InMemoryWebAuthnStore;
use NeoFramework\OAuth\WebAuthn\WebAuthnService;

$webauthn = new WebAuthnService(
    rpId: 'app.example.com',
    rpName: 'MinhaApp',
    origin: 'https://app.example.com',
    store: new InMemoryWebAuthnStore(),
);

// Registro de passkey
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

// Autenticação com verificação de assinatura, origem, desafio e detector de clone (signCount)
$authChallenge = $webauthn->beginAuthentication('user-42');
$authenticated = $webauthn->finishAuthentication(
    expected: $authChallenge,
    credentialIdB64u: $assertion['credentialId'],
    clientDataJsonB64u: $assertion['clientDataJSON'],
    authenticatorDataB64u: $assertion['authenticatorData'],
    signatureB64u: $assertion['signature'],
);
```
