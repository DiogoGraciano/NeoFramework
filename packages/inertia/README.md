# NeoFramework Inertia

Pacote opcional do protocolo Inertia.js (v1 e v2) para o NeoFramework Core, com suporte a partial reloads, props `Lazy`/`Defer`/`Always`/`Merge`, integração com `Vite`, Server-Side Rendering (`HttpSsrGateway`), middleware PSR-15, isolamento em runtimes persistentes via `RequestScopeContext` e assertions fluentes com `AssertableInertia`.

```bash
composer require neoframework/inertia
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Renderização básica (`Inertia::render`)

```php
use NeoFramework\Core\Vite;
use NeoFramework\Inertia\Inertia;

$inertia = new Inertia(
    vite: Vite::instance(),
    defaultVersion: '2026.01',
);

$inertia->share('appName', 'Minha App');

// No controller (retorna PSR-7 ResponseInterface):
$response = $inertia->render('Users/Index', [
    'users' => $users,
])->toResponse($request);
```

- Quando o header `X-Inertia: true` está presente, `toResponse($request)` retorna JSON `200` com `X-Inertia: true` e `Vary: X-Inertia`.
- Caso contrário, renderiza o documento HTML completo com `<div id="app" data-page="...">` devidamente escapado e tags do `Vite`.
- Para redirecionamentos externos ou recargas completas, use `$inertia->location('/login', $request)` (`409` + `X-Inertia-Location` para requisições Inertia, `302` + `Location` para requisições normais).

## Props especiais e Partial Reloads

O pacote implementa todas as props do protocolo Inertia v1/v2, com suporte a notação por ponto (`auth.user.name`) em `X-Inertia-Partial-Data` e `X-Inertia-Partial-Except`:

```php
$response = $inertia->render('Dashboard', [
    // Avaliada em cargas normais; ignorada em partial reloads que não a peçam
    'summary' => static fn (): array => $metrics->summary(),

    // LazyProp: nunca avaliada na carga inicial; só em partial reload explícito
    'filters' => $inertia->lazy(static fn (): array => $repo->filterOptions()),

    // DeferProp (Inertia v2): registrada em `deferredProps` por grupo e buscada depois
    'chart' => $inertia->defer(static fn (): array => $analytics->chart(), group: 'analytics'),

    // AlwaysProp: sempre avaliada e incluída, mesmo em partial reloads ou X-Inertia-Partial-Except
    'flash' => $inertia->always(static fn (): ?string => $session->getFlash('success')),

    // MergeProp (Inertia v2): registrada em `mergeProps` para append/merge incremental no cliente
    'feed' => $inertia->merge(static fn (): array => $repo->latestPosts()),
])->toResponse($request);
```

## Middleware PSR-15 (`InertiaMiddleware`) e Runtimes Persistentes

`Inertia` armazena props compartilhadas, versão e override de root view em `NeoFramework\Core\Http\RequestScopeContext::current()` quando executa dentro de um `RequestScope` (FrankenPHP, RoadRunner, Swoole, Workerman) e implementa `ResettableInterface`.

```php
use NeoFramework\Inertia\Middleware\InertiaMiddleware;
use Psr\Http\Message\ServerRequestInterface;

$middleware = new InertiaMiddleware(
    inertia: $inertia,
    sharedCallback: static fn (ServerRequestInterface $request): array => [
        'auth.user' => $request->getAttribute('user'),
    ],
    versionCallback: static fn (): string => md5_file(__DIR__ . '/public/build/manifest.json') ?: '',
    rootView: static fn (array $page, string $head, string $body): string => <<<HTML
        <!DOCTYPE html>
        <html lang="pt-BR">
        <head><meta charset="utf-8">{$head}</head>
        <body>{$body}</body>
        </html>
        HTML,
);
```

- Adiciona `Vary: X-Inertia` em todas as respostas.
- Em requisições `GET` com `X-Inertia: true`, se `X-Inertia-Version` divergir da versão do servidor, responde `409 Conflict` com `X-Inertia-Location`.
- Em requisições `PUT`, `PATCH` ou `DELETE` com `X-Inertia: true`, converte status `302` em `303 See Other`.
- Restaura o estado do `Inertia` no bloco `finally`, mesmo quando o handler lança exceções.

## Server-Side Rendering (`HttpSsrGateway`)

```php
use NeoFramework\Inertia\Inertia;
use NeoFramework\Inertia\Ssr\HttpSsrGateway;

$inertia = new Inertia(
    vite: Vite::instance(),
    ssrGateway: new HttpSsrGateway(
        url: 'http://127.0.0.1:13714/render',
        throwOnError: false, // retorna null em falhas e cai no fallback CSR com data-page
    ),
);
```

## Testes com `AssertableInertia`

`AssertableInertia::fromResponse($response)` aceita tanto respostas JSON (`X-Inertia: true`) quanto respostas HTML (`<div id="app" data-page="...">`):

```php
use NeoFramework\Inertia\Testing\AssertableInertia;

AssertableInertia::fromResponse($response)
    ->component('Users/Index')
    ->url('/users?page=2')
    ->version('2026.01')
    ->has('users', 10)
    ->where('users.0.name', 'Maria')
    ->missing('secret');
```
