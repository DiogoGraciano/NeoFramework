# Respostas e streaming

`Response` cobre JSON, HTML, texto e redirect. Recursos com semântica própria — arquivos, cache condicional, streaming e SSE — vivem em factories dedicadas para que respostas simples não paguem custo adicional.

## Arquivos e downloads

```php
use NeoFramework\Core\Http\FileResponseFactory;

return FileResponseFactory::download($caminho, 'relatório.pdf', 'application/pdf', $request);
return FileResponseFactory::inline($caminho, mediaType: 'image/png', request: $request);
return FileResponseFactory::fromString($csv, 'export.csv', 'text/csv');
```

Passar `$request` habilita `Range` e revalidação condicional. Toda resposta de arquivo já emite `ETag`, `Last-Modified`, `Accept-Ranges` e `X-Content-Type-Options: nosniff`. `Content-Disposition` segue a RFC 6266, emitindo o nome em ASCII e UTF-8.

### Requisições parciais (`Range`)

- Intervalo válido devolve `206 Partial Content` com `Content-Range` e `Content-Length` do trecho enviado.
- Intervalo insatisfazível devolve `416 Range Not Satisfiable` com `bytes */tamanho`.
- Múltiplos intervalos são atendidos como `200` com o arquivo inteiro.
- `If-Range` é respeitado: retomar o download de um arquivo modificado entrega a versão completa atualizada.

## Cache condicional (`ETag` / `304`)

```php
use NeoFramework\Core\Http\CacheControl;

return $this->json($dados)
    ->withEtag($versao)
    ->withCacheControl(CacheControl::private(60));
```

`CacheControl` oferece construtores tipados (`noStore()`, `private()`, `public()`, `mustRevalidate()`), evitando erros de digitação que poderiam expor conteúdo privado em CDNs.

Registre `NeoFramework\Core\Middleware\ConditionalRequestMiddleware` para responder `304 Not Modified` automaticamente em respostas `200` de `GET`/`HEAD` que já declarem `ETag` ou `Last-Modified`. A comparação de `ETag` é fraca e `If-None-Match` tem precedência sobre `If-Modified-Since`.

## Streaming

```php
use NeoFramework\Core\Http\StreamedResponseFactory;

return StreamedResponseFactory::json($repositorio->cursor());

return StreamedResponseFactory::stream(static function () use ($linhas): \Generator {
    foreach ($linhas as $linha) {
        yield implode(',', $linha) . "\n";
    }
}, 'text/csv');
```

O corpo é consumido sob demanda em blocos de 8 KB pelo `ResponseEmitter`, mantendo o uso de memória constante mesmo para exportações grandes.

## Server-Sent Events (SSE)

```php
use NeoFramework\Core\Http\{ServerSentEvent, StreamedResponseFactory};

return StreamedResponseFactory::eventStream(static function () use ($fila): \Generator {
    foreach ($fila->consumir() as $mensagem) {
        yield new ServerSentEvent(
            json_encode($mensagem, JSON_THROW_ON_ERROR),
            event: 'mensagem',
            id: $mensagem->id,
        );
    }
});
```

A resposta já inclui `Content-Type: text/event-stream` e `X-Accel-Buffering: no` (evitando buffering no Nginx). Quebras de linha em `id` ou `event` são recusadas na construção para impedir injeção de eventos no fluxo.

## Cookies

```php
use NeoFramework\Core\Http\Cookie;

return $response->withCookieObject(
    new Cookie('sessao', $token, httpOnly: true, secure: true, sameSite: 'Strict')
);
```

`withCookie()` também continua disponível com argumentos nomeados. `SameSite=None` sem `Secure` é recusado na construção, evitando cookies descartados silenciosamente pelo navegador em produção.
