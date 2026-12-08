# Roteamento

## Prefixos

```php
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\{Route, RoutePrefix};
use NeoFramework\Core\Response;

#[RoutePrefix('/api/v1', name: 'api.v1.')]
final class OrderController extends Controller
{
    #[Route('/orders/{id:\d+}', ['GET'], name: 'orders.show')]
    public function show(int $id): Response
    {
        return $this->json(['id' => $id]);
    }
}
```

O prefixo de nome é concatenado cru, sem separador implícito — quem escreve decide se usa `.`, `:` ou nada. Uma action sem nome não ganha nome automaticamente apenas por existir o prefixo.

## Gerando URLs

```php
route('api.v1.orders.show', ['id' => 7]);        // /api/v1/orders/7
route_url('api.v1.orders.show', ['id' => 7]);    // https://exemplo.test/api/v1/orders/7
```

`route_url()` exige `app.url` configurado em `Config/app.php`. Sem ele não há como determinar o host canônico com segurança atrás de proxies.

### Validação de constraints na geração

```php
route('api.v1.orders.show', ['id' => 'abc']);
// InvalidArgumentException: O valor de 'id' não satisfaz a restrição da rota
```

Se um parâmetro não satisfizer a regex declarada na rota, a geração falha imediatamente em vez de produzir um link quebrado que retornaria `404`.

## URLs assinadas

Para confirmação de e-mail, downloads temporários e webhooks de retorno onde a autorização viaja na própria URL:

```php
use NeoFramework\Core\Exceptions\ForbiddenException;
use NeoFramework\Core\Routing\UrlGeneratorFactory;

$link = signed_route('confirmar', ['token' => $t], expiresInSeconds: 3600);

if (!UrlGeneratorFactory::signer()->isValid($request->getRequestTarget())) {
    throw new ForbiddenException();
}
```

A assinatura cobre path **e** query string, usa `hash_equals()` e utiliza a chave `crypto.authentication_key` (`SECONDKEY`) — separada da chave de criptografia (`FIRSTKEY`). `isValid()` retorna `false` indistintamente para assinatura ausente, alterada ou expirada.

## `OPTIONS` automático e `405`

- O matcher responde `OPTIONS` automaticamente com `204` e o header `Allow`, sem invocar o controller — essencial para preflights de CORS.
- Um path existente chamado com método não permitido retorna `405 Method Not Allowed` com o header `Allow`.
- Paths desconhecidos retornam `404 Not Found`.

## Detecção de rotas inalcançáveis

`php neof route:cache` recusa rotas que nunca poderão ser alcançadas por estarem completamente sombreadas por outra rota anterior:

```text
Rotas inalcançáveis:
  GET /users/{slug:[a-z]+} (users.by-slug) nunca é alcançada:
  GET /users/{id} (users.show) casa tudo que ela casaria.
```

O critério é conservador: reporta apenas cobertura demonstrável segmento a segmento. Sobreposição parcial (como `{id:\d+}` e `{slug:[a-z]+}`) é permitida. Nomes e paths exatamente duplicados são recusados na compilação em qualquer boot.

## Host e subdomínio

```php
use NeoFramework\Core\Attributes\{Route, RouteHost};

#[RouteHost('{tenant}.example.com')]
final class PainelController extends Controller
{
    #[Route('/painel', ['GET'], name: 'painel')]
    public function painel(string $tenant): Response
    {
        return $this->json(['tenant' => $tenant]);
    }
}
```

Regras do casamento por host:

- Variáveis do host chegam à action junto com as do path (e precisam existir na assinatura da action).
- A constraint padrão de placeholder no host é `[^.]+`, evitando que `{tenant}.example.com` case subdomínios de vários níveis (`a.b.example.com`).
- A porta é ignorada (`example.com` casa `example.com:8080`) e o casamento é case-insensitive.
- Rotas sem `#[RouteHost]` casam qualquer host; rotas restritas têm precedência sobre rotas abertas no mesmo path.
- `#[RouteHost]` no método sobrescreve o da classe.
- `route_url()` preenche o host a partir do padrão da própria rota.

> [!WARNING]
> `#[RouteHost]` sozinho não é fronteira de segurança porque o header `Host` vem do cliente. Configure `http.trusted_hosts` em `Config/http.php` ou filtre hosts desconhecidos no proxy reverso.

## Prioridade e defaults

```php
#[Route('/artigos/{id:\d+}', ['GET'], name: 'artigos.id', priority: 10)]
#[Route('/relatorio/{formato?}', ['GET'], defaults: ['formato' => 'pdf'])]
```

- Maior `priority` é avaliada primeiro (empates mantêm a ordem de declaração).
- `defaults` preenche placeholders opcionais ausentes; o valor enviado na URL sempre prevalece.

## Grupos e API programática

Para registrar grupos de rotas compartilhando prefixo, host, nome ou middlewares sem duplicar controllers, crie `Config/routes.php` retornando um callable que recebe `RouteRegistrar`:

```php
<?php
declare(strict_types=1);

use App\Controllers\UserController;
use App\Middleware\ApiAuth;
use NeoFramework\Core\Routing\RouteRegistrar;

return function (RouteRegistrar $routes): void {
    $routes->group(
        ['prefix' => '/api/v1', 'name' => 'api.v1.', 'middleware' => [ApiAuth::class]],
        function (RouteRegistrar $r): void {
            $r->get('/users', [UserController::class, 'index'], name: 'users.index');
            $r->post('/users', [UserController::class, 'store'], name: 'users.store');
        },
    );
};
```

- `prefix` e `name` acumulam com grupos externos; `middleware` concatena.
- `host`, `priority`, `defaults` e `csrf` sobrescrevem o valor do grupo externo.
- Rotas programáticas e por atributos entram na mesma coleção, compartilhando checagens de duplicidade, `route:list`, `route:cache` e geração OpenAPI.

## Fallback

```php
use NeoFramework\Core\Attributes\RouteFallback;

#[RouteFallback(['GET'])]
public function notFound(): Response
{
    return $this->html('<h1>Página não encontrada</h1>', 404);
}
```

Substitui o `404` padrão apenas depois que todas as rotas falharam (não afeta `405`). Dois fallbacks para o mesmo método são recusados na compilação.
