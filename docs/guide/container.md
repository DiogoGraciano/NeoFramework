# Injeção de dependências

O NeoFramework usa [PHP-DI](https://php-di.org/) como container PSR-11 (`NeoFramework\Core\Container`), com **autowiring** e suporte a atributos habilitados por padrão.

## Injeção automática no construtor

Controllers, middlewares, listeners e serviços recebem suas dependências automaticamente pelos tipos declarados no construtor:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\OrderService;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Response;
use Psr\Log\LoggerInterface;

final class OrderController extends Controller
{
    public function __construct(
        private readonly OrderService $orders,
        private readonly LoggerInterface $logger,
    ) {
        parent::__construct();
    }

    #[Route('/orders/{id:\d+}', ['GET'], name: 'orders.show')]
    public function show(int $id): Response
    {
        $this->logger->info('Consultando pedido', ['order_id' => $id]);

        return $this->json($this->orders->find($id));
    }
}
```

## Registrando bindings em `Config/container.php`

Interfaces e implementações da aplicação são registradas em `Config/container.php`. Você pode retornar instâncias, factories ou helpers do PHP-DI (`DI\autowire`, `DI\factory`, `DI\get`):

```php
<?php
declare(strict_types=1);

use App\Auth\AppUserProvider;
use App\Repositories\OrderRepository;
use App\Repositories\PdoOrderRepository;
use Diogodg\Neoorm\Query\Database;
use NeoFramework\Core\Auth\UserProviderInterface;
use function DI\autowire;
use function DI\factory;

return [
    Database::class => factory(static fn (): Database => Database::fromConfig()),
    UserProviderInterface::class => autowire(AppUserProvider::class),
    OrderRepository::class => autowire(PdoOrderRepository::class),
];
```

## Atributo `#[Inject]`

Quando precisar injetar uma entrada nomeada do container ou fazer injeção por propriedade/método, use `DI\Attribute\Inject`:

```php
use DI\Attribute\Inject;

final class PaymentGateway
{
    public function __construct(
        #[Inject('stripe.api_key')] private readonly string $apiKey,
    ) {}
}
```

## Bindings padrão fornecidos pelo Core

O container já registra contratos PSR e serviços do framework prontos para injeção:

| Contrato / Classe | Implementação padrão |
|---|---|
| `Psr\Log\LoggerInterface` | `Logger::instance()` (Monolog configurado por `Config/logging.php`) |
| `Psr\Http\Message\*FactoryInterface` (PSR-17) | `GuzzleHttp\Psr7\HttpFactory` |
| `ConfigRepositoryInterface` e `*Config` (`AppConfig`, `AuthConfig`, `MailConfig`, etc.) | Carregados e validados a partir de `Config/*.php` |
| `UserProviderInterface` | `NullUserProvider` (troque em `Config/container.php` ao ativar auth) |
| `TokenRepositoryInterface` | `InMemoryTokenRepository` ou `PdoTokenRepository` (conforme `auth.tokens.driver`) |
| `GuardRegistry`, `SessionGuard`, `BearerTokenGuard`, `JwtGuard`, `JwtService` | Registrados conforme `Config/auth.php` |
| `PolicyRegistry`, `Authorizer`, `LoginThrottle` | Camada de autorização e proteção de login |
| `ValidatorInterface` | `RespectValidator` |
| `RateLimiterInterface`, `RateLimitPolicyRegistry` | Montados via `RateLimiterFactory` |
| `MailerInterface` | `NeoFramework\Core\Email` |
| `MetricsExporterInterface` | `NullMetricsExporter` (opt-in) |
| `TracerInterface` | `NullTracer` (opt-in) |

## Serviços com estado em runtimes persistentes

Em servidores de processo longo (FrankenPHP, RoadRunner, Swoole), instâncias singleton do container sobrevivem entre requisições. Qualquer serviço compartilhado que acumule estado por requisição deve:

1. Implementar `NeoFramework\Core\Http\ResettableInterface` (método `reset(): void`).
2. Ser declarado em `Config/runtime.php`:

```php
// Config/runtime.php
return [
    'stateful_services' => [
        App\Client\StatefulApiClient::class,
    ],
];
```

O `Application` chama `reset()` automaticamente ao final de cada requisição, e `php neof doctor --runtime` valida que nenhuma classe declarada ali deixou de implementar o contrato.
