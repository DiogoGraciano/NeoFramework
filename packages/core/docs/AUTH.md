# Autenticação e autorização

O Core não conhece modelos nem ORM. A aplicação implementa `UserProviderInterface`
para transformar um identificador persistido em `IdentityInterface` e registra essa
implementação no container. O identificador deve ser estável e serializável como string.

```php
// Config/container.php
return [
    UserProviderInterface::class => new AppUserProvider(),
    TokenRepositoryInterface::class => new DatabaseTokenRepository(),
];
```

Use `SessionGuard` para autenticação web. `login()` rotaciona o ID da sessão e o
token CSRF; `logout()` invalida a sessão inteira; `attempt()` integra automaticamente
o `LoginThrottle` ao login. Para APIs, `BearerTokenGuard` emite tokens opacos de
256 bits, guarda somente o SHA-256, aceita expiração, escopos, revogação e refresh.

## Persistência de tokens em banco (`PdoTokenRepository`)

`InMemoryTokenRepository` serve apenas para testes. Em produção, use o
`PdoTokenRepository` incluído no Core — compatível com PostgreSQL, MySQL e SQLite,
sem acoplamento ao ORM:

```php
// Config/auth.php
return [
    'tokens' => [
        'driver' => env('AUTH_TOKENS_DRIVER', 'pdo'),
        'table' => env('AUTH_TOKENS_TABLE', 'auth_access_tokens'),
    ],
];
```

Quando `auth.tokens.driver` é `'pdo'`, o container resolve automaticamente o `\PDO`
registrado (ou `Diogodg\Neoorm\Connection::getConnection()` quando a NeoORM está presente).
Você também pode criar a tabela com `$repo->ensureTable()` ou embutir o DDL retornado por
`PdoTokenRepository::schemaStatements($driver, $table)` em uma migração. O repositório
oferece ainda `revokeAllForIdentity()` e `pruneExpired()`.

## Adapter JWT opcional (`JwtService` e `JwtGuard`)

O Core oferece um guard opcional de **JWT** (HMAC `HS256`, `HS384`, `HS512`, sem
dependências externas), desligado por padrão para preservar tokens opacos como padrão:

```php
// Config/auth.php
return [
    'jwt' => [
        'enabled' => env('AUTH_JWT_ENABLED', true),
        'secret' => (string) env('AUTH_JWT_SECRET', ''), // mínimo 32 bytes
        'algorithm' => env('AUTH_JWT_ALGORITHM', 'HS256'),
        'issuer' => env('AUTH_JWT_ISSUER'),
        'audience' => env('AUTH_JWT_AUDIENCE'),
        'ttl' => (int) (env('AUTH_JWT_TTL') ?: 3600),
        'leeway' => (int) (env('AUTH_JWT_LEEWAY') ?: 0),
        'stateless' => env('AUTH_JWT_STATELESS', false),
    ],
];
```

Com `auth.jwt.enabled = true`, o guard `'jwt'` é registrado no `GuardRegistry` e pode ser
exigido em rotas via `#[Authenticated('jwt', scopes: ['orders:write'])]`:

- **`JwtService`** impõe allowlist explícita de algoritmo (imune a `alg: none` e key confusion),
  comparação em tempo constante (`hash_equals`) e validação de `exp`, `nbf`, `iat`, `iss`, `aud` e `sub`.
- **`JwtGuard`** suporta resolução de identidade via `UserProviderInterface` (padrão) ou modo
  `stateless` (`SimpleIdentity` a partir do `sub`) e revogação por `jti`/hash sobre `TokenRepositoryInterface`.

```php
#[Authenticated]
public function profile(#[CurrentUser] IdentityInterface $user): Response {}

#[Authenticated('bearer', scopes: ['users.write'])]
#[Authorize('users.update', subject: 'id')]
public function update(string $id, UpdateUser $input): Response {}
```

Registre abilities no `PolicyRegistry`. Uma policy pode implementar `PolicyInterface`
ou ser uma closure `(IdentityInterface $identity, mixed $subject): bool`; por isso ela
continua testável sem HTTP.

```php
$policies->register('users.update', fn (IdentityInterface $user, string $id) => $user->id() === $id);
```

`#[Authenticated]` retorna 401 quando não existe identidade; `#[Authorize]` retorna
403 quando a ability não permite a ação. Para testes HTTP, use
`$client->actingAs(new SimpleIdentity('42'))`. Esse helper semeia somente o
`RequestScope` do cliente, sem alterar sessão ou estado global.

`neof auth:token <identity> --expires 60 --scope reports.read` emite o token uma
única vez; só use com um `TokenRepositoryInterface` persistente configurado em
`Config/container.php`. `neof policy:list --json` expõe as abilities registradas.

## Bloqueio de força bruta

`#[RateLimit]` conta **requisições**; `LoginThrottle` conta **falhas de credencial**.
São camadas diferentes, e a segunda é a que protege o login:

```php
#[Route('/login', ['POST'])]
#[RateLimit(policy: 'login')]
public function store(LoginRequest $input, LoginThrottle $throttle, SessionGuard $guard): Response
{
    $identity = $throttle->attempt($input->email, $this->request, function () use ($input): ?IdentityInterface {
        $user = $this->users->findByEmail($input->email);

        return $user !== null && $this->hasher->verify($input->password, $user->passwordHash()) ? $user : null;
    });

    if ($identity === null) return $this->json(['error' => 'Credenciais inválidas.'], 401);

    $guard->login($identity);

    return $this->redirect('/');
}
```

A verificação vai dentro de um callable de propósito. Checar o bloqueio, verificar a
senha, contar a falha e zerar no sucesso é uma sequência que não pode ser cumprida pela
metade — expor os passos soltos deixaria a aplicação esquecer o `recordFailure`, que é
justamente o que dá segurança ao resto.

O bloqueio conta em **duas dimensões**, porque uma só não cobre os dois ataques:

| Dimensão | Cobre |
|---|---|
| identificador | atacante distribuído por muitos IPs varrendo **uma** conta |
| IP | um host varrendo **muitas** contas |

Um login bem-sucedido zera apenas o contador do **identificador**, mantendo o contador
do IP intacto — evitando que um atacante autentique em uma conta própria para resetar
seu bloqueio de IP durante uma varredura de credenciais. Enquanto bloqueado, `$verify`
**não é chamado**: não se chega ao `password_verify`, que é o custo de CPU que o ataque
quer provocar.

O identificador é normalizado (minúsculas, sem espaços nas pontas) e reduzido a hash
antes de virar chave — `Foo@Bar.com` e `foo@bar.com` são a mesma conta, e o e-mail cru
não tem por que ficar legível numa chave do Redis.

Ligado por padrão, em `Config/auth.php`:

```php
return ['login_throttle' => ['limit' => 5, 'window' => 900]];
```

Estourar lança `TooManyRequestsException` com `Retry-After`. `LoginFailed` e
`LoginThrottled` são despachados para auditoria — o segundo carrega `dimension`,
que distingue ataque dirigido de varredura. Nenhum dos dois carrega a senha.

Manter também `#[RateLimit(policy: 'login')]` na rota é útil: barra o volume antes
de chegar ao controller. A política `login` já vem declarada.

Rotas autenticadas por sessão mantêm CSRF ligado. Rotas com bearer token devem usar
`#[Route(..., validCsrf: false)]` somente quando não aceitarem autenticação por cookie.
