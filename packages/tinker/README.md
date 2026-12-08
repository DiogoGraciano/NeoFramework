# NeoFramework Tinker

Console interativo (REPL) opcional para o NeoFramework Core, com suporte a **PsySH** quando instalado, fallback puro em **PHP nativo (`NativePhpShell`)**, contexto pré-carregado (`TinkerContext`) e aliases automáticos de classes (`ClassAliaser`).

```bash
composer require neoframework/tinker
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Uso via CLI (`neof tinker`)

Quando `neoframework/tinker` está instalado, o comando `tinker` fica disponível automaticamente no binário `neof`:

```bash
php neof tinker
```

Avaliação única com `--execute` (`-e`):

```bash
php neof tinker --execute "User::count()"
php neof tinker -e '$config->get("app.environment")'
```

Opções disponíveis:

- `-e`, `--execute`: avalia um trecho PHP e encerra retornando o código de saída (`0` em sucesso, `1` em erro).
- `--no-alias`: desabilita o registro automático de aliases curtos de classes (`App\Models\User` -> `User`).
- `--native`: força o REPL PHP nativo mesmo quando `psy/psysh` estiver instalado.

## Shell nativo e PsySH opcional

O pacote funciona sem dependências extras usando `NativePhpShell` (com prompt `neo> `, preservação de escopo entre linhas, `$last` / `$_` para o último valor avaliado e comandos internos `vars`, `help` e `exit`/`quit`).

Para habilitar autocomplete, histórico persistente e dump colorido via [PsySH](https://psysh.org/), instale opcionalmente:

```bash
composer require --dev psy/psysh
```

O `TinkerCommand` seleciona `PsyShShell` automaticamente quando `Psy\Shell` e `Psy\Configuration` estão disponíveis (exceto com `--native`).

## Contexto inicial (`TinkerContext`)

`TinkerContext` injeta `$container` (`NeoFramework\Core\Container`), `$config` (`NeoFramework\Core\Config\ConfigRepository`) com fallback seguro caso a raiz não esteja configurada e variáveis extras personalizadas:

```php
use NeoFramework\Tinker\TinkerContext;

$context = new TinkerContext(
    extraVariables: ['appName' => 'MinhaApp'],
);

$variables = $context->variables();
// ['container' => Container, 'config' => ConfigRepository, 'appName' => 'MinhaApp']
```

## Aliases automáticos (`ClassAliaser`)

`ClassAliaser` percorre os diretórios PSR-4 configurados (por padrão `App/Models`, `App/Services`, `App/Controllers` e `App/Enums`), descobre nomes curtos únicos e descarta automaticamente nomes ambíguos presentes em mais de um namespace:

```php
use NeoFramework\Tinker\ClassAliaser;

$aliaser = new ClassAliaser([
    __DIR__ . '/App/Models' => 'App\\Models\\',
    __DIR__ . '/App/Services' => 'App\\Services\\',
]);

$aliaser->register();
// Agora `User::class` resolve para `App\Models\User` via class_alias(),
// a menos que outro diretório também defina `User`.
$aliaser->unregister();
```
