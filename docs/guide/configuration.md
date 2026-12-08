# Configuração

No NeoFramework, configuração é código PHP versionado em `Config/`, enquanto segredos e variações de ambiente ficam no `.env` (ou variáveis do sistema). O bootstrap valida os tipos e formatos no arranque: uma chave malformada falha cedo, antes de atender requisições.

## Arquivos em `Config/`

| Arquivo | Controla |
|---|---|
| `app.php` | ambiente (`dev`, `prod`, etc.) e URL canônica (`APP_URL`) |
| `http.php` | `base_path`, proxies confiáveis (`trusted_proxies`) e hosts confiáveis (`trusted_hosts`) |
| `database.php` | driver de banco (`pgsql`, `mysql`, `sqlite`) |
| `auth.php` | bloqueio de login (`login_throttle`), driver de tokens (`memory` / `pdo`) e guard JWT |
| `cache.php` | adapter de cache (`filesystem`, `redis`, `memcached`) |
| `session.php` | atributos do cookie de sessão (`same_site`, `http_only`, `secure`) |
| `cors.php` | origens, métodos, headers e credenciais CORS |
| `security_headers.php` | headers de segurança, CSP e relaxamento para Vite em dev |
| `crypto.php` | chaves `encryption_key` (`FIRSTKEY`) e `authentication_key` (`SECONDKEY`) |
| `logging.php` | canal, nível, formato (`line`/`json`), stream (`stderr`/`stdout`/`file`) e caminho |
| `mail.php` | SMTP (host, porta, credenciais, criptografia e remetente) |
| `queue.php` | driver de filas (`files`/`redis`), TTL e locks |
| `storage.php` | disco padrão (`local`/`s3`), raiz local e parâmetros S3 |
| `rate_limit.php` | store (`cache`/`redis`), estratégia (`fixed_window`/`sliding_window`), falha e políticas |
| `events.php` | mapa de listeners PSR-14 por classe de evento |
| `routes.php` | registro programático de rotas e grupos (opcional) |
| `middleware.config.php` | middlewares globais da aplicação (opcional) |
| `container.php` | bindings de DI pertencentes à aplicação |
| `runtime.php` | lista de serviços stateful (`ResettableInterface`) para workers persistentes |
| `template.php` | `cache` e `auto_escape` do motor de templates |
| `vite.php` e `vite.config.php` | ativação do Vite em produção, entrypoints, `build_path` e `hot_file` |

## Lendo valores com `env()` e `config()`

Leia variáveis de ambiente **somente** dentro de `Config/*.php`. Isso centraliza toda entrada externa da aplicação e permite que `config:cache` congele o mapa de configuração sem depender de `.env` em cada requisição.

```php
// Config/app.php
<?php
declare(strict_types=1);

return [
    'environment' => env('ENVIRONMENT') ?: 'dev',
    'url' => env('APP_URL', ''),
];
```

O helper `env()` converte automaticamente literais comuns do `.env`: `"true"` → `true`, `"false"` → `false`, `"null"` → `null` e `"empty"` → `""`.

No restante da aplicação, leia configurações já validadas via helper `config()` (notação com ponto) ou injetando os objetos tipados (`AppConfig`, `HttpConfig`, `MailConfig`, etc.) pelo container:

```php
$env = config('app.environment'); // 'dev'
$url = config('app.url', '');
```

> [!TIP]
> `app.url` deve conter uma URL absoluta (ex.: `https://app.exemplo.com`) sempre que você usar `route_url()` ou rodar a aplicação em subdiretório. Inferir o host a partir do request atrás de proxies pode vazar domínios indevidos.

## Validação e inspeção pela CLI

```bash
# Valida todos os arquivos de Config/ sem gerar cache
php neof config:validate

# Lista a configuração efetiva com segredos automaticamente ocultados
php neof config:list
php neof config:list --json
```

## Cache de metadados em produção

Em desenvolvimento, o framework relê configuração, rotas, listeners e metadados de DTOs para acelerar o ciclo de edição. Em produção, compile os quatro mapas durante o build/deploy:

```bash
php neof config:cache
php neof route:cache
php neof event:cache
php neof dto:cache
```

Para remover os caches gerados:

```bash
php neof config:clear
php neof route:clear
php neof event:clear
php neof dto:clear
```

Repita a compilação em todo deploy que altere código, `Config/` ou variáveis de ambiente. Nunca copie a pasta `Cache/` de um ambiente para outro.

> [!WARNING]
> O cache de configuração melhora o desempenho, mas **não** substitui gestão de segredos. Mantenha `.env`, chaves de criptografia e tokens fora do Git, das imagens Docker e dos logs.
