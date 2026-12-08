# NeoFramework I18n

Pacote opcional de internacionalização (i18n), formatação ICU, negociação de locale
e tradução de templates e Problem Details para o NeoFramework Core.

```bash
composer require neoframework/i18n
```

O Composer verifica automaticamente a presença da extensão PHP `ext-intl`.

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Catálogos e formatação ICU

O `Translator` aceita loaders em memória (`ArrayCatalogLoader`), arquivos PHP
(`PhpFileCatalogLoader`) ou JSON (`JsonFileCatalogLoader`), normaliza tags de
locale (`pt_BR` para `pt-BR`), aplica fallback regional (`pt-BR` -> `pt` -> `en`)
e formata mensagens com `MessageFormatter` (pluralização ICU, números e datas),
com fallback simples para `{chave}` e `:chave`.

```php
use NeoFramework\I18n\Loaders\ArrayCatalogLoader;
use NeoFramework\I18n\Translator;

$loader = new ArrayCatalogLoader([
    'pt-BR' => [
        'cart' => [
            'items' => '{count, plural, =0{Nenhum item} one{# item} other{# itens}}',
        ],
    ],
    'en' => [
        'cart' => [
            'items' => '{count, plural, =0{No items} one{# item} other{# items}}',
        ],
    ],
]);

$translator = new Translator($loader, defaultLocale: 'pt-BR', fallbackLocale: 'en');
echo $translator->trans('cart.items', ['count' => 3]); // "3 itens"
```

## Segurança em runtimes persistentes (`RequestScope`)

Em FrankenPHP, RoadRunner e Swoole o mesmo `Translator` é reutilizado entre
requisições. Quando há um `RequestScope` ativo em `RequestScopeContext::current()`,
o locale ativo fica isolado na chave `'neoframework.i18n.locale'` daquela
requisição (ou coroutine); fora de HTTP (ex.: CLI), usa propriedade de instância.
`Translator` também implementa `ResettableInterface`, restaurando o estado CLI
para `$defaultLocale` em `reset()`.

## Negociação HTTP e `LocaleMiddleware`

O `LocaleMiddleware` inspeciona fontes configuráveis (query `lang`, header
`X-Locale`, cookie `locale` e `Accept-Language` via `LocaleNegotiator`), valida
contra a lista de locales suportados, configura o `Translator`, adiciona
`Content-Language` na resposta e restaura o locale ao final em `finally`.

```php
use NeoFramework\I18n\LocaleNegotiator;
use NeoFramework\I18n\Middleware\LocaleMiddleware;

$supported = ['pt-BR', 'en'];
$middleware = new LocaleMiddleware(
    translator: $translator,
    supportedLocales: $supported,
    negotiator: new LocaleNegotiator($supported, 'pt-BR'),
);
```

## Templates (`TranslationTokenResolver`)

`TranslationTokenResolver` implementa `TokenResolverInterface` para resolver
tokens `trans.*` (`TokenKind::VARIABLE` e `TokenKind::RAW_VARIABLE`), aplicar o
modifier `trans` com parâmetros ou locale (`{greeting|trans!name=Ana!pt-BR}`),
delegar tokens desconhecidos a um resolver fallback e oferecer
`translate($key, $params)` para uso via `{i18n->translate}`.

```php
use NeoFramework\I18n\Template\TranslationTokenResolver;

$resolver = new TranslationTokenResolver($translator);
$hello = $resolver->translate('messages.welcome', ['name' => 'Ana']);
```

## RFC 9457 (`ProblemDetailsTranslator`)

`ProblemDetailsTranslator` traduz `title`, `detail` e arrays aninhados de `errors`
em payloads RFC 9457 (`application/problem+json`), preservando o texto original
quando a chave não existe no catálogo.

```php
use NeoFramework\I18n\ProblemDetailsTranslator;

$problemTranslator = new ProblemDetailsTranslator($translator);
$translated = $problemTranslator->translate([
    'type' => 'https://neoframework.dev/problems/validation',
    'title' => 'errors.validation_failed',
    'status' => 422,
    'errors' => [
        'email' => ['validation.email'],
    ],
]);
```
