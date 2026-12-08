# Ciclo HTTP

Cada requisição percorre um pipeline explícito e isolado. O framework não depende de estado global mutável para rastrear o contexto da requisição: dados transitórios vivem em um `RequestScope` e são descartados em `finally` ao fim do ciclo.

```text
Servidor / front controller
  └─▶ PSR-7 ServerRequest
        └─▶ Middleware global (ErrorHandler, SecurityHeaders, Cors, ...)
              └─▶ Router (match de rota, método, host e OPTIONS automático)
                    └─▶ Middleware da rota (RateLimit, Csrf, Auth, #[Middleware])
                          └─▶ Binding de parâmetros e validação de DTOs
                                └─▶ Action do Controller
                                      └─▶ PSR-7 Response
                                            └─▶ ResponseEmitter (único ponto de saída)
```

## Mensagens PSR-7 imutáveis

`NeoFramework\Core\Request` implementa `ServerRequestInterface` e `NeoFramework\Core\Response` implementa `ResponseInterface`. Alterações em status, headers ou cookies retornam uma **nova instância** — guarde sempre o retorno:

```php
// Errado: o retorno é descartado e o status continua 200
$this->response->withStatus(201);

// Correto:
return $this->response
    ->withStatus(201)
    ->withHeader('Location', '/products/42');
```

Essa regra é especialmente importante em middlewares: substitua a variável pela resposta retornada ao adicionar ou remover headers.

## Middleware PSR-15

Middlewares globais podem ser declarados em `Config/middleware.config.php` (retornando class-strings ou instâncias). Middlewares de controller ou action usam o atributo `#[Middleware]`. Todo middleware segue a PSR-15:

```php
<?php
declare(strict_types=1);

namespace App\Middleware;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

final class AddApplicationHeader implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        return $handler->handle($request)->withHeader('X-Application', 'NeoFramework');
    }
}
```

Um middleware pode interromper o fluxo retornando uma resposta diretamente sem chamar `$handler->handle($request)` — é exatamente assim que autenticação, CSRF, CORS e rate limiting funcionam.

## Tratamento de erros e Problem Details

Exceções HTTP (`NotFoundException`, `ForbiddenException`, `UnauthorizedException`, `TooManyRequestsException`, `ValidationException`, etc.) carregam seu código de status e são convertidas pelo `ErrorHandler`.

Quando o cliente aceita JSON (`Accept: application/json`), o erro é respondido no formato **RFC 9457 (Problem Details)** com `Content-Type: application/problem+json`:

```json
{
  "type": "https://neoframework.dev/problems/validation",
  "title": "Validation failed",
  "status": 422,
  "instance": "/api/users",
  "requestId": "9f2c1a7b40e35d18",
  "errors": {
    "email": ["email must be valid email"]
  }
}
```

Em produção (`ENVIRONMENT=prod`), exceções inesperadas nunca expõem stack trace nem mensagens internas na resposta HTTP; o detalhe completo vai apenas para o log estruturado correlacionado pelo `requestId`.

Controllers devem sempre retornar uma `ResponseInterface` (ou valor normalizável) e jamais chamar `echo`, `header()` ou `exit`.

Veja também: [Controllers e respostas](/guide/controllers), [Roteamento](/reference/routing) e [Respostas e streaming](/reference/responses).
