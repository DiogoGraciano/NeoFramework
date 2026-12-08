# Comece aqui

O **NeoFramework** exige **PHP 8.4+** (testado em 8.4, 8.5 e 8.6) e **Composer**. O ecossistema é publicado em pacotes modulares sob `neoframework/*`: instale o skeleton, o Core (`neoframework/core`), a NeoORM (`neoframework/orm`) e adicione módulos opcionais via Composer com todas as dependências resolvidas automaticamente.

## Requisitos

- PHP **8.4 ou superior** com as extensões `pdo`, `json`, `mbstring`, `intl`, `openssl`, `fileinfo` e `simplexml`
- Composer
- Node.js 20.19+ ou 22.12+ (opcional — necessário apenas se você usar o pipeline de assets com Vite/Tailwind)

## Instalação

### Novo projeto a partir do skeleton oficial

O pacote **`neoframework/skeleton`** entrega a estrutura inicial pronta de uma aplicação (`App/`, `Config/`, `public/`, `resources/`, `Tests/`, `neof` e Vite + Tailwind v4):

```bash
composer create-project neoframework/skeleton meu-projeto
cd meu-projeto
```

O comando já instala `neoframework/core` (com a NeoORM) e gera o arquivo `.env` a partir de `.env.example`.

### Em um projeto Composer existente

Instale o núcleo do framework via Composer:

```bash
# Core HTTP + NeoORM (recomendado)
composer require neoframework/core

# Ou apenas a NeoORM de forma standalone
composer require neoframework/orm
```

O pacote expõe os binários `vendor/bin/neof` (CLI do framework) e `vendor/bin/neoorm` (CLI dedicada da NeoORM). O pacote guarda-chuva `neoframework/neoframework` também continua disponível trazendo Core + ORM juntos.

### Módulos opcionais

Adicione recursos opcionais conforme a necessidade do projeto — o Composer instala automaticamente o adapter e todas as dependências dele:

```bash
composer require neoframework/image-gd       # Redimensionamento, EXIF e WebP via GD
composer require neoframework/opentelemetry  # Traces e métricas OpenTelemetry
composer require neoframework/roadrunner     # Worker HTTP PSR-7 e SessionBridge
```

> [!TIP]
> Se você estiver testando o `skeleton/` **dentro do clone do monorepo**, configure o repositório local antes de instalar:
> `composer config repositories.monorepo '{"type":"path","url":"../packages/*","options":{"symlink":true}}' && composer config minimum-stability dev && composer install`.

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
