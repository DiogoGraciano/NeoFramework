# NeoFramework HTTP Client

Cliente HTTP PSR-18 imutável e fluente para o NeoFramework Core, com retry com backoff exponencial e `Retry-After`, circuit breaker por serviço, redação automática de headers sensíveis em logs e eventos, integração com `TracerInterface` e `FakeHttpClient` para testes determinísticos.

```bash
composer require neoframework/http-client
```

O Composer instala automaticamente o cliente PSR-18 padrão (`guzzlehttp/guzzle` e `guzzlehttp/psr7`) junto com as interfaces PSR de cache, eventos e logging.

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Cliente fluente e imutável

Cada método `with*()` devolve uma nova instância sem mutar a anterior:

```php
use NeoFramework\HttpClient\HttpClient;

$api = (new HttpClient())
    ->withBaseUri('https://api.example.com/v1')
    ->withBearerToken($token)
    ->withTimeout(5.0)
    ->asJson();

$response = $api->post('/orders', ['sku' => 'NEO-42', 'qty' => 2])->throw();
$order = $response->json();
```

## Retry, Circuit Breaker e Observabilidade

```php
use NeoFramework\HttpClient\CircuitBreaker;
use NeoFramework\HttpClient\HeaderRedactor;
use NeoFramework\HttpClient\HttpClient;
use NeoFramework\HttpClient\RetryPolicy;

$client = (new HttpClient())
    ->withBaseUri('https://payments.example.com')
    ->withRetry(new RetryPolicy(maxAttempts: 3, baseDelayMs: 100, multiplier: 2.0, maxDelayMs: 5_000))
    ->withCircuitBreaker(new CircuitBreaker(failureThreshold: 5, cooldownSeconds: 30, cache: $cachePool))
    ->withTracer($tracer)
    ->withLogger($logger)
    ->withDispatcher($dispatcher)
    ->withRedactor(new HeaderRedactor(['X-Internal-Secret']));
```

- `RetryPolicy`: aplica backoff exponencial com jitter opcional e respeita o header numérico `Retry-After` (limitado a `maxDelayMs`).
- `CircuitBreaker`: alterna entre `Closed`, `Open` e `HalfOpen` via `ClockInterface`, aceitando armazenamento em memória ou `Psr\Cache\CacheItemPoolInterface`.
- `HeaderRedactor`: mascara automaticamente headers sensíveis (`Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key`, `X-Auth-Token` e extras configurados) antes de registrar logs ou despachar eventos PSR-14.
- `TracerInterface`: abre spans `http.client` com `http.method` e `http.url`, registra exceções em falha e finaliza o span no `finally`.

## Testes com `FakeHttpClient`

```php
use NeoFramework\HttpClient\HttpClient;
use NeoFramework\HttpClient\Testing\FakeHttpClient;
use Psr\Http\Message\RequestInterface;

$fake = (new FakeHttpClient())
    ->preventStrayRequests()
    ->fake([
        'https://api.example.com/users/*' => FakeHttpClient::json(['id' => 1, 'name' => 'Diogo']),
        'https://api.example.com/retry' => [
            FakeHttpClient::response('unavailable', 503),
            FakeHttpClient::json(['ok' => true]),
        ],
    ]);

$client = new HttpClient($fake);
$response = $client->get('https://api.example.com/users/1');

$fake->assertSentCount(1);
$fake->assertSent(static fn (RequestInterface $request): bool => $request->getMethod() === 'GET');
```
