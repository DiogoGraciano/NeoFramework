# Tinker (REPL)

O módulo `NeoFramework\Tinker` adiciona um console PHP interativo (REPL) ao NeoFramework Core, com suporte automático ao **PsySH** quando instalado, fallback puro em **PHP nativo (`NativePhpShell`)**, escopo inicial pré-carregado (`TinkerContext`) e registro automático de aliases curtos de classes (`ClassAliaser`).

## Instalação

```bash
composer require neoframework/tinker
```

Para habilitar autocomplete, histórico persistente e saída colorida com [PsySH](https://psysh.org/), instale opcionalmente:

```bash
composer require --dev psy/psysh
```

## Uso via CLI (`neof tinker`)

Quando `neoframework/tinker` está instalado, o comando `tinker` (`TinkerCommand`) fica disponível na CLI `neof`:

```bash
php neof tinker
```

Para avaliar uma única expressão ou trecho PHP e encerrar imediatamente (retornando código `0` em sucesso ou `1` em erro):

```bash
php neof tinker --execute "User::count()"
php neof tinker -e '$config->get("app.environment")'
```

Opções aceitas por `TinkerCommand`:

- `-e`, `--execute`: avalia um único snippet PHP e encerra.
- `--no-alias`: desabilita o registro automático de aliases curtos via `ClassAliaser`.
- `--native`: força o uso do `NativePhpShell` mesmo quando `psy/psysh` está instalado.

## Shell nativo e PsySH (`ShellInterface`)

`TinkerCommand` seleciona `PsyShShell` automaticamente quando `PsyShShell::isAvailable()` retorna `true` (`Psy\Shell` e `Psy\Configuration` presentes), exceto quando `--native` é informado.

Sem dependências externas, `NativePhpShell` oferece:

- Prompt `neo> ` e preservação de variáveis no escopo entre linhas.
- Variáveis `$last` e `$_` contendo o último valor avaliado.
- Comandos internos `vars` (lista variáveis do escopo), `help` / `?` e `exit` / `quit`.

## Contexto inicial (`TinkerContext`)

`TinkerContext` prepara as variáveis iniciais disponíveis no REPL — `$container` (`NeoFramework\Core\Container`), `$config` (`NeoFramework\Core\Config\ConfigRepositoryInterface`, com fallback seguro quando a raiz do projeto não possui configuração carregável) e variáveis extras personalizadas:

```php
<?php
declare(strict_types=1);

use NeoFramework\Tinker\TinkerContext;

$context = new TinkerContext(
    container: $container,
    config: $config,
    extraVariables: ['appName' => 'MinhaApp'],
);

$variables = $context->variables();
// ['container' => Container, 'config' => ConfigRepositoryInterface, 'appName' => 'MinhaApp']
```

## Aliases automáticos (`ClassAliaser`)

`ClassAliaser` percorre os diretórios PSR-4 configurados, descobre nomes curtos únicos e registra um autoloader SPL sob demanda com `class_alias()`. Nomes ambíguos presentes em mais de um namespace são descartados automaticamente.

Por padrão (`ClassAliaser::defaultDirectories()`), são inspecionados `App/Models` (`App\Models\`), `App/Services` (`App\Services\`), `App/Controllers` (`App\Controllers\`) e `App/Enums` (`App\Enums\`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Tinker\ClassAliaser;

$aliaser = new ClassAliaser([
    __DIR__ . '/App/Models' => 'App\\Models\\',
    __DIR__ . '/App/Services' => 'App\\Services\\',
]);

$aliaser->register();
// `User::class` resolve para `App\Models\User` via class_alias(),
// a menos que outro diretório configurado também possua `User`.
$aliaser->unregister();
```

> [!NOTE]
> Use `ClassAliaser::aliases()` para listar todos os mapeamentos não ambíguos descobertos ou `ClassAliaser::resolve($shortName)` para consultar um alias específico.

Veja também [CLI (`neof`)](/reference/cli).
