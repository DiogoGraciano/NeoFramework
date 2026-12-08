# Cliente HTTP

O módulo `NeoFramework\HttpClient` oferece um cliente HTTP PSR-18 imutável e fluente com suporte a retry com backoff exponencial, circuit breaker por serviço, redação automática de headers sensíveis em logs e eventos, tracing via `TracerInterface` e `FakeHttpClient` para testes determinísticos.

## Instalação

```bash
composer require neoframework/http-client
```

O pacote instala automaticamente `guzzlehttp/guzzle`, `guzzlehttp/psr7` e as interfaces PSR-18, PSR-7, PSR-6, PSR-14 e PSR-3 necessárias.

## Cliente fluente e respostas (`HttpClient` e `HttpResponse`)

`HttpClient` aceita qualquer `Psr\Http\Client\ClientInterface` no construtor (usando `GuzzleHttp\Client` por padrão). Todos os métodos `with*()`, `asJson()` e `asForm()` retornam uma nova instância imutável sem alterar a anterior:

```php
<?php
declare(strict_types=1);

use NeoFramework\HttpClient\HttpClient;

$api = (new HttpClient())
    ->withBaseUri('https://api.example.com/v1')
    ->withBearerToken($token)
    ->withTimeout(5.0)
    ->withQuery(['api_version' => '2026-01'])
    ->asJson();

// Envia POST JSON, lança HttpRequestException se status >= 400 e decodifica o JSON
$order = $api
    ->post('/orders', ['sku' => 'NEO-42', 'qty' => 2])
    ->throw()
    ->json();
```

Estão disponíveis atalhos para `get()`, `post()`, `put()`, `patch()`, `delete()`, `head()`, além de `request(string $method, string $uri, array $options = [])` (com suporte a `headers`, `query`, `json`, `form_params`/`form` e `body`) e `send(RequestInterface $request)` para requisições PSR-7 diretas.

### Helpers de `HttpResponse`

- **Status:** `status(): int`, `ok(): bool` (`200`), `successful(): bool` (`2xx`), `redirect(): bool` (`3xx`), `clientError(): bool` (`4xx`), `serverError(): bool` (`5xx`) e `failed(): bool` (`>= 400`).
- **Conteúdo:** `body(): string`, `json(bool $associative = true): mixed`, `header(string $name): string`, `headers(): array` e `toPsrResponse(): ResponseInterface`.
- **Exceção:** `throw(): self` lança `NeoFramework\HttpClient\Exceptions\HttpRequestException` quando `failed()` for `true`.

## Retry, Circuit Breaker e Observabilidade

Configure políticas de resiliência e telemetria de forma declarativa:

```php
<?php
declare(strict_types=1);

use NeoFramework\HttpClient\{CircuitBreaker, HeaderRedactor, HttpClient, RetryPolicy};

$client = (new HttpClient())
    ->withBaseUri('https://payments.example.com')
    ->withRetry(new RetryPolicy(
        maxAttempts: 3,
        baseDelayMs: 100,
        multiplier: 2.0,
        maxDelayMs: 10_000,
        jitter: true,
        retryStatuses: [408, 429, 500, 502, 503, 504],
        retryOnExceptions: true,
    ))
    ->withCircuitBreaker(
        breaker: new CircuitBreaker(
            failureThreshold: 5,
            cooldownSeconds: 30,
            windowSeconds: 60,
            cache: $cachePool, // Psr\Cache\CacheItemPoolInterface (opcional; padrão em memória)
        ),
        serviceKey: 'payments-api', // opcional; padrão é o host da URI
    )
    ->withTracer($tracer)
    ->withLogger($logger)
    ->withDispatcher($dispatcher)
    ->withRedactor(new HeaderRedactor(['X-Internal-Secret']));
```

- **`RetryPolicy`:** calcula backoff exponencial com jitter opcional (`random_int(delay/2, delay)`) e respeita automaticamente o header numérico `Retry-After` (em segundos, limitado a `maxDelayMs`).
- **`CircuitBreaker`:** alterna entre os estados `CircuitState::Closed`, `CircuitState::Open` e `CircuitState::HalfOpen`. Em `Open`, bloqueia novas chamadas lançando `CircuitOpenException` (que implementa `Psr\Http\Client\ClientExceptionInterface`). Respostas `>= 500` ou exceções de transporte contam como falha; respostas `< 500` registram sucesso e resetam o circuito.
- **`HeaderRedactor`:** mascara `Authorization`, `Proxy-Authorization`, `Cookie`, `Set-Cookie`, `X-Api-Key`, `X-Auth-Token` e headers extras configurados como `'[REDACTED]'` antes de enviar logs ou eventos PSR-14. Credenciais embutidas na URI (`user:pass@host`) também são removidas dos logs e spans.
- **Tracing e Eventos PSR-14:** abre o span `http.client` (`http.method`, `http.url`, `http.status_code`), registra exceções e despacha `HttpRequestSending`, `HttpResponseReceived` e `HttpRequestFailed`.

## Testes com `FakeHttpClient`

`FakeHttpClient` implementa `Psr\Http\Client\ClientInterface` com suporte a stubs por wildcard ou método+URL, sequências de resposta, bloqueio de requisições não stubadas e asserções PHPUnit:

```php
<?php
declare(strict_types=1);

use NeoFramework\HttpClient\HttpClient;
use NeoFramework\HttpClient\Testing\FakeHttpClient;
use Psr\Http\Message\RequestInterface;

$fake = (new FakeHttpClient())
    ->preventStrayRequests()
    ->fake([
        'GET https://api.example.com/users/*' => FakeHttpClient::json(['id' => 1, 'name' => 'Diogo']),
        'https://api.example.com/retry' => [
            FakeHttpClient::response('unavailable', 503),
            FakeHttpClient::json(['ok' => true]),
        ],
    ]);

$client = new HttpClient($fake);
$response = $client->get('https://api.example.com/users/1');

$fake->assertSentCount(1);
$fake->assertSent(static fn (RequestInterface $req): bool => $req->getMethod() === 'GET');
$fake->assertNotSent(static fn (RequestInterface $req): bool => str_contains((string) $req->getUri(), '/admin'));
```

> [!TIP]
> Para testar `CircuitBreaker` sem esperas reais, injete [`FakeClock`](/operations/testing#fakes-oficiais) no construtor do `CircuitBreaker` e um `$sleeper` no-op no construtor de `RetryPolicy`. Veja também [Observabilidade](/operations/observability) e [Eventos](/operations/events).
