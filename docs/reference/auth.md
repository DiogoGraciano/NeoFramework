# Autenticação e autorização

O Core não acopla autenticação a um modelo específico de usuário. A aplicação implementa `UserProviderInterface` para resolver um identificador em `IdentityInterface` e registra essa implementação em `Config/container.php`:

```php
// Config/container.php
use App\Auth\AppUserProvider;
use NeoFramework\Core\Auth\UserProviderInterface;
use function DI\autowire;

return [
    UserProviderInterface::class => autowire(AppUserProvider::class),
];
```

## Guards disponíveis

### `SessionGuard` (aplicações web)

- `login()` rotaciona automaticamente o ID da sessão (`regenerateId`) e o token CSRF.
- `logout()` invalida a sessão inteira e despacha `UserLoggedOut`.
- `attempt()` integra automaticamente o `LoginThrottle`.

### `BearerTokenGuard` (APIs com tokens opacos)

Emite tokens opacos de 256 bits, persiste apenas o hash SHA-256, suporta expiração, escopos, revogação e refresh.

#### Persistência de tokens em banco (`PdoTokenRepository`)

`InMemoryTokenRepository` destina-se apenas a testes. Em produção, habilite `PdoTokenRepository` (compatível com PostgreSQL, MySQL e SQLite) em `Config/auth.php`:

```php
// Config/auth.php
return [
    'tokens' => [
        'driver' => env('AUTH_TOKENS_DRIVER', 'pdo'),
        'table'  => env('AUTH_TOKENS_TABLE', 'auth_access_tokens'),
    ],
];
```

Quando `auth.tokens.driver` é `'pdo'`, o container resolve automaticamente o `\PDO` registrado (ou `Diogodg\Neoorm\Connection::getConnection()` quando a NeoORM está configurada). Crie a tabela via `$repo->ensureTable()` ou inclua o DDL de `PdoTokenRepository::schemaStatements($driver, $table)` em uma migração. O repositório também expõe `revokeAllForIdentity()` e `pruneExpired()`.

### `JwtGuard` e `JwtService` (JWT opcional)

O framework inclui um guard JWT (HMAC `HS256`, `HS384`, `HS512`, sem dependências externas), desativado por padrão:

```php
// Config/auth.php
return [
    'jwt' => [
        'enabled'   => env('AUTH_JWT_ENABLED', true),
        'secret'    => (string) env('AUTH_JWT_SECRET', ''), // mínimo 32 bytes
        'algorithm' => env('AUTH_JWT_ALGORITHM', 'HS256'),
        'issuer'    => env('AUTH_JWT_ISSUER'),
        'audience'  => env('AUTH_JWT_AUDIENCE'),
        'ttl'       => (int) (env('AUTH_JWT_TTL') ?: 3600),
        'leeway'    => (int) (env('AUTH_JWT_LEEWAY') ?: 0),
        'stateless' => env('AUTH_JWT_STATELESS', false),
    ],
];
```

Com `auth.jwt.enabled = true`, o guard `'jwt'` fica disponível em `#[Authenticated('jwt', scopes: ['orders:write'])]`:

- **`JwtService`** impõe allowlist explícita de algoritmo (imune a `alg: none` e key confusion), comparação em tempo constante (`hash_equals`) e validação de `exp`, `nbf`, `iat`, `iss`, `aud` e `sub`.
- **`JwtGuard`** resolve o usuário via `UserProviderInterface` (padrão) ou opera em modo `stateless` (`SimpleIdentity` a partir do `sub`), com suporte a revogação por `jti`/hash via `TokenRepositoryInterface`.

## Protegendo rotas e autorizando ações

```php
use NeoFramework\Core\Attributes\{Authenticated, Authorize, CurrentUser, Route};
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Response;

#[Route('/profile', ['GET'])]
#[Authenticated]
public function profile(#[CurrentUser] IdentityInterface $user): Response
{
    return $this->json(['id' => $user->id()]);
}

#[Route('/api/users/{id}', ['PUT'], validCsrf: false)]
#[Authenticated('bearer', scopes: ['users.write'])]
#[Authorize('users.update', subject: 'id')]
public function update(string $id, UpdateUser $input): Response
{
    // ...
}
```

Registre abilities no `PolicyRegistry` usando classes que implementam `PolicyInterface` ou closures `(IdentityInterface $identity, mixed $subject): bool`:

```php
$policies->register('users.update', fn (IdentityInterface $user, string $id): bool => $user->id() === $id);
```

- `#[Authenticated]` retorna `401 Unauthorized` quando não há identidade válida.
- `#[Authorize]` retorna `403 Forbidden` quando a policy nega acesso.
- Em testes HTTP, use `$client->actingAs(new SimpleIdentity('42'))` (isola a identidade no `RequestScope`, sem alterar sessão global).
- Pela CLI: `php neof auth:token <identity> --expires 60 --scope reports.read` emite um token opaco e `php neof policy:list --json` lista as abilities registradas.

## Bloqueio de força bruta (`LoginThrottle`)

`#[RateLimit]` conta **requisições**; `LoginThrottle` conta **falhas de credencial** em duas dimensões: **identificador** (impede ataque distribuído contra uma conta) e **IP** (impede varredura de um host contra muitas contas).

```php
use NeoFramework\Core\Attributes\{RateLimit, Route};
use NeoFramework\Core\Auth\{IdentityInterface, LoginThrottle, SessionGuard};

#[Route('/login', ['POST'])]
#[RateLimit(policy: 'login')]
public function store(LoginRequest $input, LoginThrottle $throttle, SessionGuard $guard): Response
{
    $identity = $throttle->attempt($input->email, $this->request, function () use ($input): ?IdentityInterface {
        $user = $this->users->findByEmail($input->email);

        return $user !== null && $this->hasher->verify($input->password, $user->passwordHash())
            ? $user
            : null;
    });

    if ($identity === null) {
        return $this->json(['error' => 'Credenciais inválidas.'], 401);
    }

    $guard->login($identity);

    return $this->redirect('/');
}
```

Detalhes importantes:

- Um login bem-sucedido zera apenas o contador do **identificador**, mantendo o contador do IP intacto.
- Enquanto bloqueado, o callable de verificação **não** é executado (evitando custo de CPU no `password_verify`), e `TooManyRequestsException` é lançada com `Retry-After`.
- O identificador é normalizado e transformado em hash antes de virar chave no store.
- Eventos `LoginFailed` e `LoginThrottled` são despachados para auditoria (nunca carregam a senha).

Configure o limite em `Config/auth.php`:

```php
return [
    'login_throttle' => [
        'limit'  => 5,
        'window' => 900, // segundos
    ],
];
```

> [!WARNING]
> Rotas autenticadas por sessão devem manter CSRF ativado. Use `validCsrf: false` somente em endpoints que aceitam exclusivamente token no header (`bearer` ou `jwt`).
