# NeoFramework — Skeleton de Aplicação

Esqueleto inicial de referência para aplicações construídas com o **NeoFramework** (PHP 8.4+), já configurado com `App/`, `Config/`, `public/`, `Migrations/`, `Tests/`, CLI `neof` e pipeline de front-end com **Vite + Tailwind CSS v4**.

📚 **Documentação completa:** [diogograciano.github.io/NeoFramework](https://diogograciano.github.io/NeoFramework/)

## Requisitos

- **PHP 8.4 ou superior** com `ext-pdo`, `ext-json`, `ext-mbstring`, `ext-intl`, `ext-openssl`, `ext-fileinfo` e `ext-simplexml`
- **Composer**
- **Node.js 20.19+ ou 22.12+** e npm (opcional — necessário apenas para compilar assets com Vite)

## Como usar

### 1. Criar um novo projeto fora deste repositório

Copie a pasta `skeleton/` para o diretório do seu projeto:

```bash
git clone --depth 1 https://github.com/DiogoGraciano/NeoFramework.git neo-tmp
cp -R neo-tmp/skeleton meu-projeto
rm -rf neo-tmp
cd meu-projeto
```

Atualize o `composer.json` do novo projeto para consumir o pacote oficial do Packagist (remova o bloco `repositories` local e substitua a dependência no `require` por `neoframework/neoframework`):

```json
{
    "require": {
        "php": ">=8.4",
        "neoframework/neoframework": "^2.1"
    }
}
```

Instale as dependências e crie seu `.env`:

```bash
composer install
cp .env.example .env
```

### 2. Testar localmente dentro do clone do NeoFramework

Se você já clonou o repositório `DiogoGraciano/NeoFramework` e quer testar o skeleton diretamente ligado ao código local, basta rodar:

```bash
cd skeleton
composer install
cp .env.example .env
```

## Executando localmente

### Servidor PHP embutido

```bash
php -S localhost:8000 -t public
```

Rotas iniciais prontas em [`App/Controllers/Main/HomeController.php`](App/Controllers/Main/HomeController.php):

- `GET /` — página inicial (usa o layout `Main` quando o Vite está ativo ou compilado)
- `GET /health` — endpoint JSON `{ "status": "ok" }`

### Assets com Vite e Tailwind v4 (opcional)

```bash
npm install
php neof vite:dev   # servidor de desenvolvimento com HMR (ou: npm run dev)
php neof build      # build de produção em public/build/ (ou: npm run build)
```

Em produção, ative `VITE_ENABLED_IN_PRODUCTION=true` no `.env` e publique o diretório `public/build/`.

## Estrutura do projeto

```text
.
├── App/
│   ├── Controllers/      # Controllers HTTP (ex.: Main/HomeController.php)
│   ├── Enums/            # Enums do domínio
│   ├── Interfaces/       # Contratos da aplicação
│   ├── Middleware/       # Middlewares PSR-15
│   ├── Models/           # Models da NeoORM (+ Generated/)
│   ├── Services/         # Serviços de negócio
│   └── View/
│       ├── Layout/       # Layouts (ex.: Main.php)
│       └── Templates/    # Templates HTML (ex.: main.html)
├── Config/               # Configuração versionada por área (app, auth, cache, database, ...)
├── Migrations/           # Migrações SQL e snapshots da NeoORM
├── Tests/                # Testes PHPUnit (ex.: HomeTest.php)
├── public/               # Única pasta exposta pelo servidor web (index.php)
├── resources/            # Entrypoints CSS e JS para o Vite
├── .env.example          # Modelo de variáveis de ambiente
├── neof                  # Wrapper local da CLI vendor/bin/neof
├── phpunit.xml           # Configuração do PHPUnit
├── schedule.php          # Tarefas recorrentes do Scheduler
└── vite.config.js        # Configuração do Vite + Tailwind v4
```

## Comandos mais usados

```bash
# Diagnóstico e validação
php neof about
php neof config:validate
php neof route:list
php neof doctor

# Scaffolding (aceita subpastas como Admin/Products)
php neof make:controller Products
php neof make:request CreateProduct
php neof make:middleware ApiAuth
php neof make:policy OrderPolicy
php neof make:job SendReceipt
php neof make:command SyncCatalog
php neof make:test ProductsTest

# Banco de dados e NeoORM (PostgreSQL, MySQL e SQLite 3)
php neof model:types
php neof migration:generate --name=initial --down
php neof migration:up
php neof migration:down --step=1
php neof db:seed
php neof db:check --strict

# OpenAPI 3.1
php neof openapi:export --output public/openapi.json

# Caches de produção (executar no deploy)
php neof config:cache
php neof route:cache
php neof event:cache
php neof dto:cache

# Filas e agendamentos
php neof queue:work default
php neof schedule:run

# Testes
./vendor/bin/phpunit
```

## Próximos passos

Consulte a documentação completa do NeoFramework para detalhes de [roteamento](https://diogograciano.github.io/NeoFramework/reference/routing), [validação e DTOs](https://diogograciano.github.io/NeoFramework/reference/validation), [autenticação e JWT](https://diogograciano.github.io/NeoFramework/reference/auth), [OpenAPI 3.1](https://diogograciano.github.io/NeoFramework/reference/openapi), [NeoORM](https://diogograciano.github.io/NeoFramework/orm/) e [runtimes persistentes](https://diogograciano.github.io/NeoFramework/operations/runtimes).

## Licença

[MIT](LICENSE)
