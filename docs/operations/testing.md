# Testes e fakes

O NeoFramework foi desenhado para testar todo o ciclo HTTP em memória, sem servidor web, sem superglobais e sem output buffering.

## Testes HTTP com `HttpTestCase` e `TestClient`

`HttpTestCase` sobe o `HttpKernel` real em memória e devolve um `TestResponse` com asserções fluentes:

```php
<?php
declare(strict_types=1);

namespace Tests;

use App\Controllers\UserController;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Testing\HttpTestCase;

final class UserTest extends HttpTestCase
{
    protected function controllers(): array
    {
        return [UserController::class];
    }

    public function testShowUser(): void
    {
        $this->actingAs(new SimpleIdentity('42'))
            ->getJson('/users/42')
            ->assertOk()
            ->assertJsonPath('id', '42');
    }

    public function testMethodNotAllowed(): void
    {
        $this->delete('/users/1')
            ->assertMethodNotAllowed()
            ->assertAllows(['GET', 'HEAD']);
    }
}
```

Você também pode instanciar o cliente diretamente:

```php
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Testing\TestClient;

TestClient::forControllers([UserController::class])
    ->actingAs(new SimpleIdentity('42'))
    ->withHeader('X-Tenant', 'acme')
    ->getJson('/users/42')
    ->assertOk();
```

Recursos do `TestClient`:

- **Isolamento:** `actingAs()` popula apenas o `RequestScope` do cliente, sem tocar em sessão ou estado global.
- **Cookie jar:** mantém cookies entre requisições do mesmo cliente para testar fluxos de login e sessão.
- **Helpers:** `withBasePath()`, `withHeader()`, `withCsrfToken()`, `postMultipart()` e `TestClient::uploadedFile()`.

## Fakes oficiais

Todos os fakes estão em `NeoFramework\Core\Testing` (e `NeoFramework\Core\Storage\InMemoryDisk`):

| Fake | Substitui | Asserções / utilidade |
|---|---|---|
| `FakeQueue` | `Jobs\Interfaces\Client` | `assertPushed`, `assertNotPushed`, `assertPushedTimes`, `assertNothingPushed` |
| `FakeDispatcher` | `EventDispatcherInterface` | `assertDispatched`, `assertNotDispatched`, `assertDispatchedTimes`, `assertNothingDispatched` |
| `FakeMailer` | `Mail\MailerInterface` | `assertSent`, `assertSentTo`, `assertSentTimes`, `assertNothingSent` |
| `FakeCache` | Pool de `Cache` | Instala pool em memória (`FakeCache::install()` / `uninstall()`) |
| `FakeClock` | `RateLimit\ClockInterface` | Relógio fixo e avançável para testar janelas de rate limit e expiração |
| `InMemoryDisk` | `Storage\DiskInterface` | Disco em memória para testar `FileStorage` e uploads |

Exemplo com `FakeQueue`:

```php
use App\Jobs\SendReceipt;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\QueueManager;
use NeoFramework\Core\Testing\FakeQueue;

$queue = new FakeQueue();
QueueManager::getInstance()->setClient($queue);

$this->postJson('/api/orders', ['item_id' => 1])->assertCreated();

$queue->assertPushed(
    SendReceipt::class,
    fn (JobEntity $job): bool => ($job->getArgs()['orderId'] ?? null) === 7,
);
```

> [!TIP]
> Com `FakeCache::install()`, lembre-se de chamar `FakeCache::uninstall()` no `tearDown()` para restaurar o comportamento padrão.

## Transação automática por teste (`DatabaseTransactions`)

Para testes de integração com banco de dados sem precisar truncar tabelas entre casos:

```php
use NeoFramework\Core\Testing\DatabaseTransactions;
use PHPUnit\Framework\TestCase;

final class OrderRepositoryTest extends TestCase
{
    use DatabaseTransactions;
}
```

O trait abre uma transação no `setUp()` e executa rollback no `tearDown()` — mesmo quando uma asserção falha.

## Executando testes da aplicação

```bash
php neof test
# ou diretamente:
./vendor/bin/phpunit
```
