# Rate limiting

Aplique limites na classe do controller ou em uma action específica com `#[RateLimit]`; a declaração da action sobrescreve a da classe.

```php
use NeoFramework\Core\Attributes\{RateLimit, Route};
use NeoFramework\Core\RateLimit\RateLimitKey;

#[Route('/api/items', ['GET'])]
#[RateLimit(limit: 60, window: 60, key: RateLimitKey::UserOrIp)]
public function index(): Response
{
    // ...
}
```

- `window` é definido em segundos.
- Respostas permitidas incluem `RateLimit-Limit`, `RateLimit-Remaining` e `RateLimit-Reset` (timestamp Unix).
- Ao exceder o limite, a aplicação responde `429 Too Many Requests` (Problem Details em JSON) com `Retry-After`.
- Chaves disponíveis: `RateLimitKey::Ip`, `RateLimitKey::User` e `RateLimitKey::UserOrIp`.

## Políticas nomeadas

Centralize políticas reutilizáveis em `Config/rate_limit.php`:

```php
// Config/rate_limit.php
return [
    'policies' => [
        'login' => ['limit' => 5, 'window' => 900, 'key' => 'ip'],
        'api'   => ['limit' => 60, 'window' => 60, 'key' => 'user_or_ip'],
    ],
];
```

```php
#[RateLimit(policy: 'api')]
public function index(): Response {}
```

Uma política malformada interrompe o bootstrap com o nome dela na mensagem, e referenciar uma política inexistente faz `php neof route:cache` falhar com código `1`.

> [!TIP]
> Para endpoints de login, combine `#[RateLimit(policy: 'login')]` com [`LoginThrottle`](/reference/auth#bloqueio-de-forca-bruta-loginthrottle): o primeiro limita volume por IP e o segundo conta falhas de credencial por conta e por IP.

## Store e estratégia

```php
// Config/rate_limit.php
return [
    'store'      => 'redis',          // 'cache' | 'redis'
    'strategy'   => 'sliding_window', // 'fixed_window' | 'sliding_window'
    'on_failure' => 'open',           // 'open' | 'closed'
    'redis'      => [
        'host'     => env('REDIS_HOST', ''),
        'port'     => 6379,
        'password' => env('REDIS_PASSWORD', ''),
        'prefix'   => 'neoframework:rl:',
        'timeout'  => 0.5,
    ],
];
```

- **`store = 'cache'`:** adequado para processo único, desenvolvimento e testes.
- **`store = 'redis'`:** obrigatório em produção com múltiplos workers; executa incremento e expiração atomicamente em script Lua.
- **`strategy = 'fixed_window'`:** contador simples por janela fixa.
- **`strategy = 'sliding_window'`:** pondera a janela anterior para eliminar picos duplos na virada da janela.

## Comportamento em falha do backend (`on_failure`)

- **`open`:** permite a passagem da requisição quando o store falha (prioriza disponibilidade).
- **`closed`:** responde `429` quando o store falha (recomendado para login, recuperação de senha e rotas críticas de segurança).

Nos dois modos, a falha é registrada em nível `error` sem vazar IP ou identificador do usuário no log.

## Contratos e testes

`RateLimiterInterface`, `RateLimitStoreInterface` e `ClockInterface` são desacoplados e substituíveis em `Config/container.php`. Nos testes, combine `FakeClock` e `InMemoryRateLimitStore` para cenários 100% determinísticos.
