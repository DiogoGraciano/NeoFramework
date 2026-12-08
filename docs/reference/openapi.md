# OpenAPI 3.1

O NeoFramework gera especificações **OpenAPI 3.1.0** nativamente a partir da tabela de rotas (`#[Route]` e `Config/routes.php`), dos metadados compilados dos DTOs (`DtoMetadata`), dos atributos de validação e dos atributos de segurança (`#[Authenticated]`, `#[Authorize]`, `#[RateLimit]`). Nenhuma dependência externa é necessária.

## O que é inferido automaticamente

| Origem no código | Resultado no documento OpenAPI |
|---|---|
| `#[Route('/api/orders/{id:\d+}', ['GET'], name: 'orders.show')]` | Path `/api/orders/{id}`, `operationId: orders.show` e parâmetro `in: path` tipado pela assinatura da action |
| DTO com `#[FromBody]` (ou padrão em `POST`/`PUT`/`PATCH`/`DELETE`) | `requestBody` em `application/json` com schema em `#/components/schemas` e campos obrigatórios |
| `#[FromQuery]`, `#[FromRoute]`, `#[FromHeader]` | `parameters` com `in: query`, `path` ou `header` |
| `#[Email]`, `#[Length]`, `#[Rule('between'\|'min'\|'max'\|'url'\|'uuid'\|'in'\|'regex')]` | `format`, `minLength`, `maxLength`, `minimum`, `maximum`, `enum`, `pattern` |
| `#[Sensitive]` | `format: password` e `writeOnly: true` |
| `#[ListOf(...)]` e `BackedEnum` | Arrays tipados (`items`) e schemas de enum reutilizáveis |
| `#[Authenticated('bearer' \| 'jwt' \| 'session')]` | `components.securitySchemes`, `security` na operação e resposta `401` (`ProblemDetails`) |
| `#[Authorize]` | Resposta `403` (`ProblemDetails`) |
| DTO vinculado na action | Resposta `422` (`ProblemDetails`) |
| `#[RateLimit]` | Resposta `429` (`ProblemDetails`) |

## Atributos opcionais de documentação

Use os atributos em `NeoFramework\Core\Attributes` para enriquecer tags, descrições e schemas de resposta:

```php
use NeoFramework\Core\Attributes\{
    Authenticated,
    Authorize,
    OpenApiExclude,
    OpenApiOperation,
    OpenApiResponse,
    OpenApiTag,
    Route,
};

#[OpenApiTag('Orders', 'Gerenciamento de pedidos')]
final class OrderController extends Controller
{
    #[Route('/api/orders', ['POST'], validCsrf: false, name: 'orders.create')]
    #[Authenticated('jwt', scopes: ['orders:write'])]
    #[Authorize('orders.create')]
    #[OpenApiOperation(summary: 'Cria um pedido', description: 'Valida os itens e cria o pedido.')]
    #[OpenApiResponse(status: 201, description: 'Pedido criado', schema: OrderResponse::class)]
    public function store(CreateOrderRequest $input): Response
    {
        // ...
    }

    #[Route('/internal/ping', ['GET'])]
    #[OpenApiExclude]
    public function ping(): Response
    {
        return $this->text('pong');
    }
}
```

`#[OpenApiResponse]` é repetível e aceita `isList: true` para respostas de coleção (`type: array`). `#[OpenApiExclude]` pode ser aplicado na classe ou no método para omitir rotas internas ou páginas HTML da especificação.

## Exportação pela CLI

```bash
# Imprime o OpenAPI 3.1 JSON no stdout
php neof openapi:export

# Grava em arquivo filtrando apenas rotas sob /api
php neof openapi:export \
  --output public/openapi.json \
  --prefix /api \
  --title "Minha API" \
  --api-version 1.2.0 \
  --server https://api.exemplo.com
```

Quando `--server` não é informado, o comando usa `app.url` se estiver configurado.

## Servindo a spec e o Swagger UI em HTTP

Para expor o JSON e a interface interativa do Swagger UI diretamente pela aplicação (restrinja fora de produção ou proteja com autenticação quando apropriado):

```php
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\{OpenApiExclude, Route};
use NeoFramework\Core\OpenApi\{OpenApiDocument, OpenApiGenerator, OpenApiInfo};
use NeoFramework\Core\{Response, RouteCache};

#[OpenApiExclude]
final class DocsController extends Controller
{
    #[Route('/openapi.json', ['GET'])]
    public function spec(): Response
    {
        $spec = (new OpenApiGenerator())->generate(
            RouteCache::collection(),
            new OpenApiInfo(title: 'Minha API', version: '1.0.0'),
            pathPrefix: '/api',
        );

        return OpenApiDocument::jsonResponse($spec);
    }

    #[Route('/docs', ['GET'])]
    public function ui(): Response
    {
        return OpenApiDocument::swaggerUiResponse('/openapi.json', 'Minha API');
    }
}
```
