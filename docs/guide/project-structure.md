# Estrutura do projeto

O NeoFramework é instalado como biblioteca em `vendor/`; a sua aplicação vive separada nas pastas do projeto. Essa fronteira mantém upgrades simples e impede que regras de negócio se misturem ao código do framework.

```text
meu-projeto/
├── App/
│   ├── Commands/        # Comandos CLI customizados (descobertos por neof)
│   ├── Controllers/     # Controllers HTTP
│   ├── Enums/           # Enums do domínio
│   ├── Interfaces/      # Contratos próprios da aplicação
│   ├── Jobs/            # Jobs assíncronos de fila
│   ├── Middleware/      # Middlewares PSR-15 da aplicação
│   ├── Models/          # Models da NeoORM (+ Generated/ gerado pela CLI)
│   ├── Policies/        # Policies de autorização
│   ├── Requests/        # DTOs tipados de entrada e validação
│   ├── Seeders/         # Seeders de banco de dados
│   ├── Services/        # Regras de negócio e serviços de domínio
│   └── View/
│       ├── Layout/      # Classes de layout
│       └── Templates/   # Templates HTML
├── Config/              # Configuração versionada por área
├── Migrations/          # Migrações SQL e snapshots da NeoORM (versionar)
├── Tests/               # Testes da aplicação (PHPUnit)
├── public/              # Única raiz exposta pelo servidor web
│   ├── index.php        # Front controller
│   └── build/           # Assets compilados pelo Vite (não versionar)
├── resources/           # Fontes CSS/JS para o Vite
├── Cache/               # Artefatos gerados em runtime/deploy (não versionar)
├── Logs/                # Logs locais quando stream=file (não versionar)
├── vendor/              # Dependências do Composer
├── .env                 # Segredos e variáveis de ambiente (não versionar)
├── schedule.php         # Tarefas agendadas do Scheduler
└── neof                 # Wrapper local para vendor/bin/neof
```

## Onde cada decisão fica

| Necessidade | Lugar certo |
|---|---|
| Endpoint HTTP | `App/Controllers` |
| Regra de negócio reutilizável | `App/Services` ou módulo de domínio |
| Contrato de entrada e validação | `App/Requests` |
| Middleware HTTP (PSR-15) | `App/Middleware` |
| Autorização por ability | `App/Policies` |
| Schema de tabela e tipos | `App/Models` (e `App/Models/Generated`) |
| Dados iniciais do banco | `App/Seeders` |
| Template e layout HTML | `App/View` |
| Job assíncrono | `App/Jobs` |
| Comando CLI da aplicação | `App/Commands` |
| Ajuste por ambiente / segredo | `.env` |
| Default, forma e integração | `Config/*.php` |
| Arquivo acessível via web | `public/` |

O diretório `Cache/` é completamente descartável: mapas de rotas, DTOs, eventos, configuração e templates compilados podem ser regenerados a qualquer momento.

## Ponto de entrada

`public/index.php` carrega o autoloader, fixa a raiz do projeto com `ProjectRoot::set()` e inicia o kernel:

```php
<?php
declare(strict_types=1);

require dirname(__DIR__) . '/vendor/autoload.php';

\NeoFramework\Core\Support\ProjectRoot::set(dirname(__DIR__));

use NeoFramework\Core\Kernel;

Kernel::init();
```

Essa borda é propositalmente mínima: o `HttpKernel` recebe um request PSR-7, processa a cadeia PSR-15 e devolve uma `ResponseInterface`. Apenas o `ResponseEmitter` escreve headers e corpo na saída do PHP.

Em PHP-FPM, configure Nginx ou Apache para encaminhar URLs que não correspondam a arquivos estáticos em `public/` para `public/index.php`. Para FrankenPHP, RoadRunner ou Swoole, veja [Runtimes persistentes](/operations/runtimes).

## Geração de código

Use os comandos `make:*` da CLI para criar classes já com namespace, `declare(strict_types=1)` e estrutura consistente:

```bash
php neof make:controller Products
php neof make:request CreateProduct
php neof make:middleware ApiAuthentication
php neof make:policy OrderPolicy
php neof make:job SendReceipt
php neof make:command SyncCatalog
php neof make:test ProductsController
```

Nomes aninhados aceitam `/`, por exemplo `Admin/Products`. Os geradores não sobrescrevem arquivos existentes, salvo com `--force`, e aceitam `--json` para automação. Execute `php neof stubs:publish` para copiar os templates padrão para `resources/stubs/` e personalizá-los no projeto.
