# NeoFramework Lock

Pacote opcional de locks distribuídos, coordenação sem sobreposição e middleware de idempotência PSR-15 para o NeoFramework Core.

```bash
composer require neoframework/lock
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## LockManager e `withoutOverlapping`

`LockManager` encapsula um `LockStoreInterface` com prefixo configurável (`neoframework:lock:` por padrão) e tokens de propriedade gerados via CSPRNG.

```php
use NeoFramework\Lock\LockManager;
use NeoFramework\Lock\Stores\InMemoryLockStore;

$locks = new LockManager(new InMemoryLockStore());

$lock = $locks->lock('faturamento:mensal', ttlSeconds: 30);
if ($lock->acquire()) {
    try {
        // Região crítica executada por um único worker
        $lock->refresh(30);
    } finally {
        $lock->release();
    }
}

// Ou com aquisição, execução e liberação garantida em `finally`:
$resultado = $locks->withoutOverlapping('sync:estoque', function (): string {
    return 'sincronizado';
}, ttlSeconds: 60);
```

Para aguardar até o lock ficar disponível dentro de um tempo limite, utilize `block()`:

```php
$lock = $locks->lock('pedido:123', ttlSeconds: 15);
if ($lock->block(waitSeconds: 5, sleepMs: 50)) {
    try {
        // ...
    } finally {
        $lock->release();
    }
}
```

## Stores disponíveis

- **`RedisLockStore`**: utiliza `SET ... NX EX` e scripts Lua atômicos em `release()` e `refresh()` para garantir que apenas o dono atual manipule o lock.
- **`PdoAdvisoryLockStore`**: detecta automaticamente o driver PDO (`pgsql` com `pg_try_advisory_lock`/`pg_advisory_unlock`, `mysql` com `GET_LOCK`/`RELEASE_LOCK` e `sqlite` com tabela transacional `neo_locks` via `BEGIN IMMEDIATE`).
- **`FlockLockStore`**: coordenação por arquivo no sistema de arquivos local usando `flock(..., LOCK_EX)`, sanitização com SHA-256 contra path traversal e controle de expiração por TTL.
- **`InMemoryLockStore`**: store determinístico em memória compatível com `ClockInterface`/`FakeClock` para testes.

```php
use NeoFramework\Lock\LockManager;
use NeoFramework\Lock\Stores\FlockLockStore;
use NeoFramework\Lock\Stores\PdoAdvisoryLockStore;
use NeoFramework\Lock\Stores\RedisLockStore;

// Redis
$redisStore = RedisLockStore::fromConfig(['host' => '127.0.0.1', 'port' => 6379]);

// PDO (PostgreSQL, MySQL ou SQLite)
$pdoStore = new PdoAdvisoryLockStore($pdo);

// Arquivos locais com flock
$flockStore = new FlockLockStore('/var/run/neoframework-locks');

$locks = new LockManager($redisStore);
```

## IdempotencyMiddleware (PSR-15)

`IdempotencyMiddleware` evita o processamento duplicado de requisições mutáveis (`POST`, `PUT`, `PATCH`, `DELETE`, etc.) a partir do cabeçalho `Idempotency-Key`, persistindo status, headers e corpo em qualquer `Psr\Cache\CacheItemPoolInterface` e coordenando concorrência com `LockFactoryInterface`.

```php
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
);
```

- Métodos seguros (`GET`, `HEAD`, `OPTIONS`) passam direto sem cache nem bloqueio.
- Repetições com a mesma chave e mesmo fingerprint `(method, uri, body)` retornam a resposta armazenada com `Idempotency-Replayed: true`.
- Reutilização da mesma chave com payload diferente retorna `409 Conflict` (`application/problem+json`).
- Requisições concorrentes ainda em execução para a mesma chave retornam `409 Conflict` (`application/problem+json`).
- Quando `requireKey: true` e o cabeçalho está ausente, retorna `400 Bad Request` (`application/problem+json`).
