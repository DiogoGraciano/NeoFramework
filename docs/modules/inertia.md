# Inertia.js

O módulo `NeoFramework\Inertia` implementa o protocolo **Inertia.js (v1 e v2)** sobre PSR-7 e PSR-15 para o NeoFramework Core, oferecendo *partial reloads*, props `Lazy`/`Defer`/`Always`/`Merge`, integração com `Vite`, Server-Side Rendering (`HttpSsrGateway`), isolamento por requisição em runtimes persistentes (`RequestScopeContext`) e assertions em PHPUnit com `AssertableInertia`.

## Instalação

```bash
composer require neoframework/inertia
```

## Renderização básica (`Inertia::render`)

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Vite;
use NeoFramework\Inertia\Inertia;

$inertia = new Inertia(
    vite: Vite::instance(),
    defaultVersion: '2026.01',
    rootElementId: 'app',
    viteEntrypoints: ['resources/js/app.ts'],
);

$inertia->share('appName', 'Minha App');

// No controller (retorna Psr\Http\Message\ResponseInterface):
$response = $inertia->render('Users/Index', [
    'users' => $users,
])
    ->withStatus(200)
    ->toResponse($request);
```

- Quando a requisição traz o header `X-Inertia: true`, `toResponse($request)` retorna JSON `200` (ou o status definido via `withStatus()`) com `X-Inertia: true` e `Vary: X-Inertia`.
- Caso contrário, renderiza o documento HTML inicial contendo `<div id="app" data-page="...">` devidamente escapado e as tags de entrada do `Vite`.
- Para redirecionamentos externos ou recargas completas de página, use `$inertia->location('/login', $request)`: responde `409 Conflict` com `X-Inertia-Location` em chamadas Inertia, ou `302 Found` com `Location` em requisições comuns.

`InertiaResponse` também permite sobrescrever dados por resposta com `with()`, `withViewData()`, `withVersion()`, `withRootView()`, `withHeadRenderer()`, `withVite()` e `withSsrGateway()`.

## Props especiais e Partial Reloads

O protocolo suporta notação por ponto (`auth.user.name`) em `X-Inertia-Partial-Data`, `X-Inertia-Partial-Except` e `X-Inertia-Reset`, além dos wrappers tipados do Inertia v1/v2:

```php
$response = $inertia->render('Dashboard', [
    // Closure padrão: avaliada na carga inicial; filtrada em partial reloads
    'summary' => static fn (): array => $metrics->summary(),

    // LazyProp: omitida na carga inicial; avaliada apenas quando pedida em partial reload
    'filters' => $inertia->lazy(static fn (): array => $repo->filterOptions()),

    // DeferProp (Inertia v2): registrada em `deferredProps` por grupo e carregada depois
    'chart' => $inertia->defer(static fn (): array => $analytics->chart(), group: 'analytics'),

    // AlwaysProp: sempre avaliada e incluída, mesmo em partial reloads ou X-Inertia-Partial-Except
    'flash' => $inertia->always(static fn (): ?string => $session->getFlash('success')),

    // MergeProp (Inertia v2): listada em `mergeProps` para mesclagem incremental no cliente
    'feed' => $inertia->merge(static fn (): array => $repo->latestPosts()),
])->toResponse($request);
```

## Middleware PSR-15 (`InertiaMiddleware`) e Runtimes Persistentes

`Inertia` implementa `NeoFramework\Core\Http\ResettableInterface` e isola props compartilhadas, override de versão e override de *root view* dentro de `RequestScopeContext::current()` sempre que há um `RequestScope` ativo — seguro para FrankenPHP, RoadRunner, Swoole e Workerman.

```php
<?php
declare(strict_types=1);

use NeoFramework\Inertia\Middleware\InertiaMiddleware;
use Psr\Http\Message\ServerRequestInterface;

$middleware = new InertiaMiddleware(
    inertia: $inertia,
    sharedCallback: static fn (ServerRequestInterface $request): array => [
        'auth.user' => $request->getAttribute('user'),
    ],
    versionCallback: static fn (): string => md5_file(__DIR__ . '/public/build/manifest.json') ?: '',
    rootView: static fn (array $page, string $head, string $body, array $viewData): string => <<<HTML
        <!DOCTYPE html>
        <html lang="pt-BR">
        <head><meta charset="utf-8">{$head}</head>
        <body>{$body}</body>
        </html>
        HTML,
);
```

Comportamento do `InertiaMiddleware`:

1. Aplica `rootView`, `versionCallback` e `sharedCallback` apenas durante a requisição atual.
2. Adiciona `Vary: X-Inertia` em todas as respostas.
3. Em requisições `GET` com `X-Inertia: true`, se `X-Inertia-Version` divergir de `$inertia->getVersion()`, interrompe imediatamente com `409 Conflict` e header `X-Inertia-Location`.
4. Em requisições `PUT`, `PATCH` ou `DELETE` com `X-Inertia: true`, converte redirecionamentos `302` em `303 See Other`.
5. Restaura o snapshot anterior do `Inertia` no bloco `finally`, mesmo quando ocorre exceção.

> [!NOTE]
> Em runtimes persistentes, mantenha o estado por requisição dentro do `InertiaMiddleware` ou de `share()` durante o ciclo HTTP ativo. Caso registre `Inertia` no container como serviço compartilhado, ele já participa de `Application::reset()` via `ResettableInterface`.

## Server-Side Rendering (`HttpSsrGateway`)

`HttpSsrGateway` implementa `SsrGatewayInterface` enviando o payload JSON da página via HTTP `POST` (PSR-18) para um processo SSR (como Node ou Bun):

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Vite;
use NeoFramework\Inertia\Inertia;
use NeoFramework\Inertia\Ssr\HttpSsrGateway;

$inertia = new Inertia(
    vite: Vite::instance(),
    ssrGateway: new HttpSsrGateway(
        url: 'http://127.0.0.1:13714/render',
        throwOnError: false, // padrão: retorna null em falhas e usa fallback CSR com data-page
        timeout: 2.0,
    ),
);
```

Quando o servidor SSR responde `2xx` com `{"head": ..., "body": "..."}`, o HTML retornado em `SsrResponse` é inserido diretamente na página inicial. Em caso de falha com `throwOnError: false`, o rendering degrada automaticamente para *client-side rendering*.

## Testes com `AssertableInertia`

`NeoFramework\Inertia\Testing\AssertableInertia::fromResponse($response)` inspeciona tanto respostas JSON (`X-Inertia: true`) quanto respostas HTML contendo `<div id="app" data-page="...">`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Inertia\Testing\AssertableInertia;

AssertableInertia::fromResponse($response)
    ->component('Users/Index')
    ->url('/users?page=2')
    ->version('2026.01')
    ->has('users', 10)
    ->where('users.0.name', 'Maria')
    ->hasDeferred('chart', 'analytics')
    ->hasMerge('feed')
    ->missing('secret');
```

Veja também [Views, templates e Vite](/guide/views-assets), [Runtimes persistentes](/operations/runtimes) e [Testes e fakes](/operations/testing).
