# Controllers e respostas

Um controller agrupa endpoints relacionados e herda de `NeoFramework\Core\Abstract\Controller`. A action declara método, caminho e parâmetros tipados; o framework faz o roteamento, binding, validação e emissão da resposta.

## Endpoint JSON com DTO

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Requests\CreateProduct;
use App\Services\ProductService;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Response;

final class ProductController extends Controller
{
    public function __construct(private readonly ProductService $products)
    {
        parent::__construct();
    }

    #[Route('/api/products', ['POST'], validCsrf: false, name: 'products.store')]
    public function store(CreateProduct $input): Response
    {
        $product = $this->products->create($input);

        return $this->json($product, 201)
            ->withHeader('Location', route('products.show', ['id' => $product->id]));
    }
}
```

Ao declarar `CreateProduct $input`, o framework faz o binding e valida todos os campos **antes** de executar a action. Dados inválidos retornam `422` automaticamente sem tocar na regra de negócio.

## Lendo dados da requisição

### Por atributos na assinatura (recomendado)

Os atributos tornam explícita a origem de cada parâmetro:

```php
use NeoFramework\Core\Attributes\{FromBody, FromHeader, FromQuery, FromRoute, Route};

#[Route('/api/products/{id:\d+}', ['GET'], name: 'products.show')]
public function show(
    #[FromRoute] int $id,
    #[FromQuery('include')] ?string $include = null,
    #[FromHeader('X-Request-Id')] ?string $requestId = null,
): Response {
    return $this->json(['id' => $id, 'include' => $include, 'requestId' => $requestId]);
}
```

Use `#[FromBody]` para extrair um campo isolado do corpo. Para payloads completos ou formulários, prefira [DTOs validados](/reference/validation).

### Diretamente via `$this->req()` / `$this->request`

O `Controller` expõe `$this->request` (PSR-7 `ServerRequestInterface`) e `$this->req()` (retorna `NeoFramework\Core\Request` com helpers adicionais):

```php
$req = $this->req();

$req->get('page');          // query string
$req->post('email');        // corpo parsed (form/POST)
$req->cookie('session');    // cookie
$req->all();                // query < body < JSON < files
$req->file('avatar');       // UploadedFileInterface|array|null
$req->headerLine('Accept'); // ?string (null se ausente)
$req->bodyString();         // corpo bruto como string
$req->getBodyAsJson(true);  // JSON decodificado
$req->basePath();           // '' salvo quando instalado em subdiretório

// Helpers de paginação e detecção no Controller:
$page   = $this->page();         // int >= 1 a partir de ?page=
$offset = $this->getOffset(30);  // ($page - 1) * 30
$mobile = $this->isMobile();     // bool a partir de User-Agent
```

> [!NOTE]
> `get()`, `post()` e `cookie()` **não** escapam HTML por padrão. Passe `true` como segundo argumento somente se desejar escapar na leitura; prefira escapar na camada de visualização (veja [Auto-escaping de templates](/guide/views-assets#auto-escaping-de-html)).

## Construindo respostas

O `Controller` fornece atalhos imutáveis para os casos mais comuns:

| Intenção | Método |
|---|---|
| JSON de API | `$this->json($data, 200)` |
| HTML (string ou `Layout`) | `$this->html($layout, 200)` |
| Texto simples | `$this->text('ok', 200)` |
| Redirecionamento interno | `$this->redirect('/login', 302)` |
| Redirecionamento externo (`http`/`https`) | `$this->redirectTo('https://exemplo.com', 302)` |
| Download, Range, streaming ou SSE | `FileResponseFactory` / `StreamedResponseFactory` |

`$this->redirect()` recusa URLs absolutas e `$this->redirectTo()` recusa esquemas diferentes de `http`/`https`, prevenindo vulnerabilidades de open redirect.

Para ETag, cache condicional (`304`), `Range`, streaming de grandes volumes, SSE e cookies seguros, consulte [Respostas e streaming](/reference/responses).

## Gerando URLs por nome

Nomeie as rotas referenciadas pela aplicação para evitar URLs duplicadas e garantir validação das constraints:

```php
route('products.show', ['id' => 42]);                    // /api/products/42
route('products.show', ['id' => 42], ['tab' => 'info']); // /api/products/42?tab=info
route_url('products.show', ['id' => 42]);                // https://app.exemplo.com/api/products/42
```

Consulte [Roteamento](/reference/routing) para prefixos, hosts, URLs assinadas, grupos e fallback.
