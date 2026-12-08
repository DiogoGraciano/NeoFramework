# Comece aqui

O **NeoFramework** exige **PHP 8.4+** (testado em 8.4, 8.5 e 8.6) e **Composer**. Um único pacote entrega o kernel HTTP, a NeoORM e os módulos oficiais.

## Requisitos

- PHP **8.4 ou superior** com as extensões `pdo`, `json`, `mbstring`, `intl`, `openssl`, `fileinfo` e `simplexml`
- Composer
- Node.js 20.19+ ou 22.12+ (opcional — necessário apenas se você usar o pipeline de assets com Vite/Tailwind)

## Instalação

### Em um projeto Composer existente ou novo

Instale o framework via Composer:

```bash
composer require neoframework/neoframework
```

O pacote expõe os binários `vendor/bin/neof` (CLI do framework) e `vendor/bin/neoorm` (CLI dedicada da NeoORM).

### Começando a partir do skeleton de referência

O repositório inclui o diretório `skeleton/` com a estrutura pronta de uma aplicação (`App/`, `Config/`, `public/`, `resources/`, `Tests/`, `neof` e Vite + Tailwind v4).

Para iniciar um projeto novo a partir dele:

```bash
git clone --depth 1 https://github.com/DiogoGraciano/NeoFramework.git neo-tmp
cp -R neo-tmp/skeleton meu-projeto
rm -rf neo-tmp
cd meu-projeto
```

Em seguida, ajuste o `composer.json` do seu novo projeto para consumir o pacote publicado no Packagist (removendo o bloco `repositories` local usado dentro do repositório do framework e apontando `require` para `neoframework/neoframework`):

```json
{
    "require": {
        "php": ">=8.4",
        "neoframework/neoframework": "^2.1"
    }
}
```

Instale as dependências e configure o ambiente:

```bash
composer install
cp .env.example .env
```

> [!TIP]
> Se você estiver apenas explorando ou testando o skeleton **dentro do clone do repositório do NeoFramework**, o `skeleton/composer.json` já aponta para os diretórios locais via path repository — basta rodar `cd skeleton && composer install`.

O arquivo `.env` guarda apenas valores específicos do ambiente e nunca deve ser versionado. Versione sempre os arquivos PHP em `Config/`.

## Servir localmente

O ponto de entrada público é `public/index.php`. Para testar sem configurar Apache ou Nginx:

```bash
php -S localhost:8000 -t public
```

Acesse `http://localhost:8000` (ou `http://localhost:8000/health`).

> [!WARNING]
> Em produção, configure o servidor web para expor **somente** `public/` como document root. Diretórios como `App/`, `Config/`, `vendor/`, `Cache/`, `Logs/` e o arquivo `.env` jamais devem ficar acessíveis via HTTP.

## Criar a primeira rota

Crie um controller em `App/Controllers/HealthController.php`:

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Response;

final class HealthController extends Controller
{
    #[Route('/health', ['GET'], name: 'health')]
    public function show(): Response
    {
        return $this->json(['status' => 'ok']);
    }
}
```

Controllers sob `App/Controllers` são descobertos automaticamente pelas rotas declaradas com atributos. A action devolve uma `Response` PSR-7 sem emitir headers nem chamar `exit`.

## Verificar a instalação

A CLI fica disponível via `php neof` (no skeleton) ou `vendor/bin/neof`:

```bash
php neof about
php neof route:list
php neof config:validate
php neof doctor
```

Antes de publicar em produção, compile os metadados que não mudam durante o release:

```bash
php neof config:cache
php neof route:cache
php neof event:cache
php neof dto:cache
```

Cada comando possui sua contraparte `:clear`. Veja [Configuração](/guide/configuration) para detalhes sobre compilação e [Runtimes persistentes](/operations/runtimes) para deploy com workers.

## Próximos passos

1. Conheça a [estrutura de um projeto](/guide/project-structure).
2. Entenda a [configuração](/guide/configuration) e a [injeção de dependências](/guide/container).
3. Crie endpoints com [controllers](/guide/controllers), [roteamento](/reference/routing) e [validação por DTOs](/reference/validation).
4. Modele tabelas e consultas tipadas com a [NeoORM](/orm/).
