# NeoFramework

Framework HTTP, ORM tipado e ecossistema completo para **PHP 8.4+** (testado em 8.4, 8.5 e 8.6), construído sobre **PSR-3, PSR-7, PSR-11, PSR-14, PSR-15 e PSR-17**.

Publicado no Packagist sob o vendor **`neoframework/*`**, distribuído em pacotes modulares independentes (`neoframework/core`, `neoframework/orm`, `neoframework/roadrunner`, `neoframework/opentelemetry`, `neoframework/image-gd` e `neoframework/skeleton`) sincronizados a partir deste monorepo.

📚 **Documentação completa:** [diogograciano.github.io/NeoFramework](https://diogograciano.github.io/NeoFramework/)

## Principais recursos

- **HTTP moderno sobre PSRs:** roteamento por atributos (`#[Route]`, `#[RoutePrefix]`, `#[RouteHost]`, `#[RouteFallback]`) e API programática (`Config/routes.php`), mensagens PSR-7 imutáveis, middlewares PSR-15, URLs nomeadas e assinadas.
- **DTOs tipados e OpenAPI 3.1:** binding e validação automática por atributos (`#[Email]`, `#[Length]`, `#[Rule]`, `#[ListOf]`, `#[Sensitive]`), erros em Problem Details (RFC 9457) e exportação nativa de especificação OpenAPI 3.1 (`php neof openapi:export`) com Swagger UI.
- **NeoORM (PostgreSQL, MySQL e SQLite 3):** schema declarado em código, geração de tipos para IDE e PHPStan (`model:types`), query builder imutável, transações com savepoints e migrações SQL versionadas com `migration:up` e `migration:down`.
- **Autenticação e autorização:** `SessionGuard`, `BearerTokenGuard` (com `PdoTokenRepository` para PostgreSQL/MySQL/SQLite), `JwtGuard` opcional (`HS256`/`HS384`/`HS512`), `PolicyRegistry` (`#[Authorize]`) e `LoginThrottle` contra força bruta.
- **Segurança por padrão:** CSRF, CORS, headers de segurança e CSP, hosts/proxies confiáveis, rate limiting (janela fixa/deslizante com script Lua no Redis), criptografia autenticada (AES-256-CBC + HMAC-SHA3-512) e auto-escaping HTML em templates.
- **Views, filas e infraestrutura:** motor de templates com integração nativa ao **Vite** (HMR e Tailwind v4), filas de jobs (`files` e `redis`), agendador (`Scheduler`), cache PSR-6 com tags, e-mail SMTP, uploads seguros em stream (local e S3) e logging estruturado com redação automática de segredos.
- **Pronto para runtimes persistentes:** suporte testado para **PHP-FPM**, **FrankenPHP**, **RoadRunner**, **Swoole** e **Workerman**, com sessão lazy (sob demanda), isolamento por `RequestScope` e reset explícito de serviços (`ResettableInterface`).
- **Módulos oficiais instaláveis via Composer:** `neoframework/image-gd` (EXIF + WebP), `neoframework/opentelemetry` (traces e métricas) e `neoframework/roadrunner` (worker + `SessionBridge`) — cada um declarando e instalando automaticamente suas próprias dependências.
- **Testes em memória:** `HttpTestCase`/`TestClient` executando o kernel real sem servidor, `DatabaseTransactions` e fakes prontos (`FakeQueue`, `FakeDispatcher`, `FakeMailer`, `FakeCache`, `FakeClock`, `InMemoryDisk`).

## Requisitos

- PHP **8.4+** com `ext-pdo`, `ext-json`, `ext-mbstring`, `ext-intl`, `ext-openssl`, `ext-fileinfo` e `ext-simplexml`
- Composer

## Instalação

### Novo projeto com o skeleton oficial

```bash
composer create-project neoframework/skeleton meu-projeto
cd meu-projeto
php -S localhost:8000 -t public
```

### Em um projeto Composer existente

```bash
# Core HTTP + NeoORM (recomendado)
composer require neoframework/core

# Ou apenas a NeoORM de forma independente
composer require neoframework/orm
```

O pacote `neoframework/core` disponibiliza os binários `vendor/bin/neof` (CLI principal) e `vendor/bin/neoorm` (CLI da NeoORM). O pacote guarda-chuva `neoframework/neoframework` também continua disponível trazendo Core + ORM juntos.

### Pacotes opcionais oficiais

Cada módulo opcional é um pacote independente no Packagist — ao instalar com `composer require`, o Composer resolve e instala automaticamente todas as dependências e extensões necessárias:

| Pacote | Comando de instalação | O que traz automaticamente |
|---|---|---|
| **Image GD** | `composer require neoframework/image-gd` | `GdImageProcessor` + validação de `ext-gd` e `ext-exif` |
| **Image Imagick** | `composer require neoframework/image-imagick` | `ImagickImageProcessor` (WebP/AVIF/HEIC + proteção pixel-bomb) |
| **ClamAV** | `composer require neoframework/clamav` | `ClamAvUploadScanner` (`UploadScannerInterface`) via TCP/Unix socket |
| **OpenTelemetry** | `composer require neoframework/opentelemetry` | `OpenTelemetryTracer` / métricas + `open-telemetry/api` |
| **RoadRunner** | `composer require neoframework/roadrunner` | `RoadRunnerWorker` / `SessionBridge` + `spiral/roadrunner-http` e `nyholm/psr7` |
| **Lock** | `composer require neoframework/lock` | Locks distribuídos (Redis, PDO, `flock`) e `IdempotencyMiddleware` |
| **I18n** | `composer require neoframework/i18n` | Tradução ICU (`ext-intl`), `LocaleMiddleware` e `ProblemDetailsTranslator` |
| **HTTP Client** | `composer require neoframework/http-client` | Cliente PSR-18 com retry, circuit breaker, tracing e `FakeHttpClient` |
| **Features** | `composer require neoframework/features` | Feature flags, rollouts determinísticos e `#[Feature]` + `FeatureGateMiddleware` |
| **Notifications** | `composer require neoframework/notifications` | Notificações (`mail`, `database`, `webhook`, SMS, WebPush) + filas |
| **Mailer Transports** | `composer require neoframework/mailer-transports` | Transportes HTTP (Resend, Postmark, Mailgun, Brevo, SES) + failover |
| **OAuth & Passkeys** | `composer require neoframework/oauth` | OAuth2/OIDC com PKCE, TOTP 2FA, recovery codes e WebAuthn/Passkeys |
| **Webhooks** | `composer require neoframework/webhooks` | Verificação HMAC + anti-replay e disparo assinado com histórico PDO |
| **Queue Database** | `composer require neoframework/queue-database` | Driver de fila PDO (`SKIP LOCKED`), DLQ, backoff, `JobChain` e `JobBatch` |
| **Queue AMQP** | `composer require neoframework/queue-amqp` | Driver AMQP/RabbitMQ com DLX e retry exponencial por TTL |
| **Queue SQS** | `composer require neoframework/queue-sqs` | Driver AWS SQS / LocalStack nativo (SigV4 sem SDK externo) |
| **Workflow** | `composer require neoframework/workflow` | Máquina de estados sobre Backed Enums, `PolicyRegistry` e Mermaid |
| **Broadcast** | `composer require neoframework/broadcast` | Tempo real via Mercure, Redis SSE e WebSockets (Swoole/Workerman) |
| **Inertia** | `composer require neoframework/inertia` | Adapter Inertia.js integrado ao Vite com lazy/defer/merge props e SSR |
| **Search** | `composer require neoframework/search` | Busca full-text (Meilisearch, Typesense, Elasticsearch e PostgreSQL `tsvector`) |
| **Serializer** | `composer require neoframework/serializer` | `#[Groups]`, `#[Sensitive]`, `JsonResource`, paginação e OpenAPI 3.1 |
| **Inspector** | `composer require neoframework/inspector` | Observabilidade persistente, `MetricsAggregator` e painel protegido |
| **Tinker** | `composer require neoframework/tinker` | REPL `php neof tinker` com aliases curtos (PsySH ou shell PHP nativo) |

Recursos embutidos no Core que usam SDKs externos sob demanda:

| Recurso | Dependência opcional |
|---|---|
| Disco S3 (`FileStorage`) | `composer require league/flysystem-aws-s3-v3` |
| Workerman (`WorkermanWorker`) | `composer require workerman/workerman` (opcional: `ext-event`) |

## Exemplo rápido

### Controller com rota, DTO validado e resposta JSON

```php
<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Requests\CreateUserRequest;
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\{Email, Length, Route, RoutePrefix, Sensitive};
use NeoFramework\Core\Response;

final readonly class CreateUserRequest
{
    public function __construct(
        #[Email] public string $email,
        #[Length(min: 8)] #[Sensitive] public string $password,
    ) {}
}

#[RoutePrefix('/api/users')]
final class UserController extends Controller
{
    #[Route('/', ['POST'], validCsrf: false, name: 'users.store')]
    public function store(CreateUserRequest $input): Response
    {
        return $this->json(['email' => $input->email], 201);
    }

    #[Route('/{id:\d+}', ['GET'], name: 'users.show')]
    public function show(int $id): Response
    {
        return $this->json(['id' => $id]);
    }
}
```

### Consulta tipada com a NeoORM

```php
use App\Models\Generated\Tables;
use Diogodg\Neoorm\Query\Database;
use function Diogodg\Neoorm\Query\{desc, eq};

$db = Database::fromConfig();
$u  = Tables::users();

$ativos = $db->select()->from($u)
    ->where(eq($u->active, true))
    ->orderBy(desc($u->created_at))
    ->limit(20)
    ->all(); // list<UsersRow>
```

## Começando com o skeleton de aplicação

O diretório [`skeleton/`](skeleton) (publicado como **`neoframework/skeleton`**) traz uma aplicação inicial pronta com `App/`, `Config/`, `public/`, `resources/` (Vite + Tailwind v4), `Tests/` e o wrapper `neof`.

Para iniciar um novo projeto:

```bash
composer create-project neoframework/skeleton meu-projeto
cd meu-projeto
php -S localhost:8000 -t public
```

Consulte [`skeleton/README.md`](skeleton/README.md) para detalhes completos da estrutura inicial e desenvolvimento local dentro do monorepo.

## Benchmarks (TechEmpower Round 23)

Medições reproduzíveis na suíte completa de **7 testes** do **TechEmpower Round 23** em PHP **8.4.28** (+ OPcache/JIT, 16 threads, PostgreSQL 17, `wrk 4.2.0`, 16 workers persistentes / 32 workers FPM — req/s, maior é melhor):

| Framework / Stack | JSON | Plaintext | DB (1) | Queries (20) | Fortunes | Updates (20) | Cached (20) |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Webman 2** (Workerman · PDO) | 470.313 | 470.924 | 182.583 | 15.246 | 145.007 | 7.186 | 435.612 |
| **NeoFramework** (`WorkermanWorker` · PDO) | **372.540** | **379.939** | **118.999** | **15.202** | **110.833** | **7.077** | **327.718** |
| **NeoFramework** (`SwooleWorker` · PDO) | **331.999** | **338.821** | **108.094** | **14.865** | **101.397** | **7.077** | **282.031** |
| **Slim 4** (FrankenPHP · PDO) | 66.259 | 62.662 | 50.199 | 10.435 | 48.714 | 6.015 | 60.122 |
| **NeoFramework** (`FrankenPhpWorker` · PDO) | **62.647** | **62.539** | **48.131** | **10.257** | **47.442** | **5.971** | **58.424** |
| **NeoFramework** (`FrankenPhpWorker` · **NeoORM 2**) | **62.241** | **59.086** | **44.058** | **7.877** | **43.721** | **4.089** | **54.737** |
| **Symfony 7.4** (FrankenPHP · PDO) | 46.794 | 43.802 | 35.514 | 8.338 | 34.707 | 5.577 | 24.664 |
| **Laravel 13.45** (Octane FrankenPHP · Eloquent) | 16.612 | 16.376 | 11.447 | 2.038 | 10.413 | 1.068 | 15.271 |
| **CodeIgniter 4** (Nginx + PHP-FPM · PDO + APCu) | 7.661 | 7.879 | 6.745 | 4.210 | 6.957 | 2.999 | 3.097 |
| **CodeIgniter 4** (FrankenPHP clássico · PDO + APCu) | 7.167 | 7.425 | 6.334 | 3.913 | 6.524 | 2.857 | 2.821 |

Em modo clássico **Nginx + PHP-FPM** (`/json`, 32 workers): **NeoFramework** `17.651 req/s` vs **Symfony 7.4** `16.212 req/s`, **Laravel 13** `7.773 req/s` e **CodeIgniter 4** `7.661 req/s` (e **RoadRunner** oficial do NeoFramework: `46.633 req/s`). Metodologia completa e instruções de reprodução em [`docs/operations/benchmarks.md`](docs/operations/benchmarks.md) e [`benchmarks/`](benchmarks).

## Documentação

A documentação completa do framework — guias, referência HTTP, CLI `neof`, **NeoORM**, módulos oficiais e operação — está em [`docs/`](docs) (VitePress) e publicada em [diogograciano.github.io/NeoFramework](https://diogograciano.github.io/NeoFramework/).

Para visualizar ou gerar o site localmente:

```bash
npm install
npm run docs:dev     # servidor local com live reload
npm run docs:build   # gera o site estático em docs/.vitepress/dist
```

## Estrutura do repositório

| Diretório | Responsabilidade |
|---|---|
| [`packages/core`](packages/core) | Kernel HTTP, roteamento, validação/DTOs, OpenAPI 3.1, auth, filas, templates, Vite e CLI `neof` |
| [`packages/orm`](packages/orm) | NeoORM: schema em código, geração de tipos, query builder tipado e migrações (`neoorm`) |
| [`packages/*`](packages/README.md) | 23 pacotes opcionais e adapters oficiais (locks, i18n, filas, auth, realtime, DX e mídia) |
| [`skeleton`](skeleton) | Esqueleto de referência para novas aplicações |
| [`docs`](docs) | Portal unificado de documentação (VitePress) |
| [`benchmarks`](benchmarks) | Suíte reproduzível TechEmpower Round 23 (Docker + `wrk`) |

## Desenvolvimento do framework

O ambiente completo de desenvolvimento e testes (PHP 8.4, PostgreSQL 17, MySQL 8, Redis, MinIO, PHP-FPM/Nginx, FrankenPHP, RoadRunner e Swoole) está definido em [`docker-compose.yml`](docker-compose.yml):

```bash
docker compose build php
docker compose build roadrunner swoole
docker compose up -d php postgres mysql redis minio
docker compose exec php composer install
```

### Scripts principais

```bash
# Valida todos os composer.json do repositório
composer validate:packages

# Estilo (PHP CS Fixer) e análise estática (PHPStan Core + NeoORM)
composer test:style
composer test:types

# Testes unitários e funcionais
composer test:orm:unit
composer test:core
composer test:all

# Integração da NeoORM (PostgreSQL e MySQL)
composer test:orm:integration

# Cobertura (piso 90%) e mutação (Infection) do Core
composer test:core:coverage
composer test:core:mutation

# Runtimes persistentes (requer fpm, nginx, frankenphp, roadrunner e swoole ativos)
composer test:core:runtime
```

## Licença

Distribuído sob a licença [MIT](LICENSE).
