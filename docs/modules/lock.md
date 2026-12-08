# Lock e Idempotência

O módulo `NeoFramework\Lock` fornece locks distribuídos exclusivos, coordenação sem sobreposição (`withoutOverlapping`) e o middleware PSR-15 `IdempotencyMiddleware` para evitar o processamento duplicado de requisições HTTP mutáveis.

## Instalação

```bash
composer require neoframework/lock
```

Dependendo do backend escolhido, habilite a extensão PHP correspondente:

- **`ext-redis`:** necessária para `RedisLockStore` (com scripts Lua atômicos).
- **`ext-pdo`:** necessária para `PdoAdvisoryLockStore` (PostgreSQL, MySQL ou SQLite).

`FlockLockStore` e `InMemoryLockStore` não exigem extensões extras.

## `LockManager` e `withoutOverlapping()`

`LockManager` implementa `LockFactoryInterface` encapsulando um `LockStoreInterface` com prefixo configurável (`'neoframework:lock:'` por padrão) e tokens de propriedade únicos gerados via CSPRNG:

```php
<?php
declare(strict_types=1);

use NeoFramework\Lock\LockManager;
use NeoFramework\Lock\Stores\InMemoryLockStore;

$locks = new LockManager(
    store: new InMemoryLockStore(),
    prefix: 'neoframework:lock:',
);

// Aquisição e liberação explícitas
$lock = $locks->lock('faturamento:mensal', ttlSeconds: 30);
if ($lock->acquire()) {
    try {
        // Região crítica executada por apenas um worker
        $lock->refresh(30); // renova o TTL enquanto pertence a este processo
    } finally {
        $lock->release();
    }
}

// Execução garantida com acquire() + release() em finally
// Lança NeoFramework\Lock\Exceptions\LockAcquisitionException se já estiver bloqueado
$resultado = $locks->withoutOverlapping(
    name: 'sync:estoque',
    callback: static fn (): string => 'sincronizado',
    ttlSeconds: 60,
);
```

Para aguardar até que o lock fique disponível dentro de um tempo limite, utilize `block()`:

```php
$lock = $locks->lock('pedido:123', ttlSeconds: 15);

if ($lock->block(waitSeconds: 5, sleepMs: 50)) {
    try {
        // Processa o pedido após adquirir o lock
    } finally {
        $lock->release();
    }
}
```

### Contratos de `LockInterface`

| Método | Descrição |
|---|---|
| `acquire(): bool` | Tenta adquirir o lock imediatamente sem bloquear |
| `block(int $waitSeconds, int $sleepMs = 50): bool` | Tenta repetidamente até o prazo expirar |
| `release(): bool` | Libera o lock apenas se o token de propriedade coincidir |
| `forceRelease(): void` | Remove o lock independentemente do dono atual |
| `refresh(int $ttlSeconds): bool` | Estende o TTL apenas se o lock ainda pertencer a esta instância |
| `isOwnedByCurrentProcess(): bool` | Verifica no store se o dono atual corresponde a `$lock->owner()` |
| `get(callable $callback): mixed` | Adquire o lock (ou lança `LockAcquisitionException`), executa o callback e libera em `finally` |
| `key(): string` / `owner(): string` | Retorna a chave prefixada e o token de propriedade |

## Stores disponíveis

| Store | Backend | Mecanismo e comportamento |
|---|---|---|
| `RedisLockStore` | Redis (`ext-redis`) | Usa `SET ... NX EX` e scripts Lua atômicos em `release()` e `refresh()` |
| `PdoAdvisoryLockStore` | PostgreSQL, MySQL, SQLite | `pg_try_advisory_lock` (`pgsql`), `GET_LOCK` (`mysql`) ou tabela `neo_locks` com `BEGIN IMMEDIATE` (`sqlite`) |
| `FlockLockStore` | Sistema de arquivos local | `flock(..., LOCK_EX)` com verificação de inode, nomes sanitizados em SHA-256 e TTL em JSON |
| `InMemoryLockStore` | Memória do processo | Determinístico com `ClockInterface` / `FakeClock`; ideal para testes |

```php
use NeoFramework\Lock\LockManager;
use NeoFramework\Lock\Stores\{FlockLockStore, PdoAdvisoryLockStore, RedisLockStore};

// Redis a partir de array de configuração
$redisStore = RedisLockStore::fromConfig([
    'host' => '127.0.0.1',
    'port' => 6379,
    'password' => '',
    'timeout' => 1.5,
    'database' => 0,
    'prefix' => '',
]);

// Ou reutilizando uma instância \Redis já conectada
$redisStore = new RedisLockStore($redis, prefix: 'app:');

// PDO (PostgreSQL, MySQL ou SQLite)
$pdoStore = new PdoAdvisoryLockStore($pdo);
// No SQLite, $pdoStore->ensureSchema() cria a tabela neo_locks (também chamada sob demanda)

// Arquivos locais com flock
$flockStore = new FlockLockStore('/var/run/neoframework-locks');

$locks = new LockManager($redisStore);
```

> [!WARNING]
> Em PostgreSQL e MySQL, locks consultivos (`pg_try_advisory_lock` e `GET_LOCK`) ficam vinculados à **conexão PDO** ativa. Em ambientes multi-worker com pool de conexões ou quando precisar de expiração independente da sessão, prefira `RedisLockStore` (ou o modo tabela transacional em SQLite).

## Idempotência HTTP (`IdempotencyMiddleware`)

`IdempotencyMiddleware` é um middleware PSR-15 que impede execução duplicada de métodos mutáveis (`POST`, `PUT`, `PATCH`, `DELETE`, etc.) usando o header `Idempotency-Key`, persistindo status, headers e corpo em qualquer `Psr\Cache\CacheItemPoolInterface` e coordenando concorrência via `LockFactoryInterface`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Lock\LockManager;
use NeoFramework\Lock\Middleware\IdempotencyMiddleware;
use NeoFramework\Lock\Stores\RedisLockStore;

$middleware = new IdempotencyMiddleware(
    cache: $cachePool, // Psr\Cache\CacheItemPoolInterface
    locks: new LockManager($redisStore),
    ttlSeconds: 86400,
    lockTtlSeconds: 30,
    headerName: 'Idempotency-Key',
    requireKey: false,
    cachePrefix: 'neoframework_idempotency_',
);
```

Comportamento por cenário:

- **Métodos seguros (`GET`, `HEAD`, `OPTIONS`):** passam direto sem bloqueio nem escrita em cache.
- **Header ausente:** se `requireKey: false` (padrão), segue normalmente; se `requireKey: true`, retorna `400 Bad Request` (`application/problem+json`).
- **Requisição repetida com mesmo fingerprint `(method, uri, body)`:** retorna a resposta original em cache com o header `Idempotency-Replayed: true`.
- **Mesma chave com payload diferente:** retorna `409 Conflict` (`Idempotency Key Conflict`) em `application/problem+json`.
- **Requisições concorrentes com a mesma chave:** a segunda requisição retorna `409 Conflict` (`Request In Flight`) em `application/problem+json`.

> [!TIP]
> Em testes unitários e de integração, combine `InMemoryLockStore` com [`FakeClock`](/operations/testing#fakes-oficiais) para validar expiração de TTL sem usar `sleep()`. Veja também [Ciclo HTTP](/guide/http-lifecycle) e [Runtimes persistentes](/operations/runtimes).
