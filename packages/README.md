# Módulos do NeoFramework

Todos os módulos sob `packages/` são mantidos e validados em conjunto neste monorepo e distribuídos como pacotes independentes no Packagist (via subtree split automatizado em [`.github/workflows/split.yml`](../.github/workflows/split.yml)).

Ao instalar qualquer pacote opcional via `composer require`, o Composer resolve e instala automaticamente todas as dependências e extensões PHP exigidas pelo módulo.

| Diretório | Pacote Packagist | Namespace | Responsabilidade | Dependências / Extensões principais |
|---|---|---|---|---|
| `packages/core` | `neoframework/core` | `NeoFramework\Core` | Kernel HTTP, roteamento, validação/DTOs, OpenAPI 3.1, auth, filas, templates, Vite e CLI `neof` | `neoframework/orm` e dependências do Core |
| `packages/orm` | `neoframework/orm` | `Diogodg\Neoorm` | ORM relacional, query builder tipado, schema e migrações (`neoorm`) | `ext-pdo`, `ext-json`, `ext-mbstring` |
| `packages/broadcast` | `neoframework/broadcast` | `NeoFramework\Broadcast` | Canais em tempo real (Mercure, Redis SSE e WebSockets Swoole/Workerman) | `neoframework/core`, `guzzlehttp/guzzle` (sugere `ext-redis`, `ext-swoole`, `workerman/workerman`) |
| `packages/clamav` | `neoframework/clamav` | `NeoFramework\ClamAv` | Scanner antivírus ClamAV (`UploadScannerInterface`) via TCP/Unix socket | `neoframework/core`, `psr/log` |
| `packages/features` | `neoframework/features` | `NeoFramework\Features` | Feature flags, rollouts graduais e gate HTTP por atributos (`#[Feature]`) | `neoframework/core`, `psr/cache` (sugere `ext-pdo`) |
| `packages/http-client` | `neoframework/http-client` | `NeoFramework\HttpClient` | Cliente HTTP PSR-18 fluente com retry, circuit breaker, tracing e `FakeHttpClient` | `neoframework/core`, `guzzlehttp/guzzle`, `psr/http-client`, `psr/cache` |
| `packages/i18n` | `neoframework/i18n` | `NeoFramework\I18n` | Tradução ICU (`MessageFormatter`), `LocaleMiddleware` e tradução de Problem Details | `neoframework/core`, `ext-intl` |
| `packages/image` | `neoframework/image-gd` | `NeoFramework\Image` | Resize, correção EXIF e conversão WebP via GD | `neoframework/core`, `ext-gd`, `ext-exif` |
| `packages/image-imagick` | `neoframework/image-imagick` | `NeoFramework\ImageImagick` | Resize, remoção de EXIF, WebP/AVIF/HEIC e proteção pixel-bomb via Imagick | `neoframework/core`, `ext-imagick` |
| `packages/inertia` | `neoframework/inertia` | `NeoFramework\Inertia` | Adapter Inertia.js (props lazy/defer/always/merge, Vite, SSR e `AssertableInertia`) | `neoframework/core`, `guzzlehttp/guzzle`, `psr/http-client` |
| `packages/inspector` | `neoframework/inspector` | `NeoFramework\Inspector` | Observabilidade persistente (requests, queries, jobs, métricas p50/p95/p99 e painel) | `neoframework/core`, `psr/http-server-middleware` (sugere `ext-pdo`) |
| `packages/lock` | `neoframework/lock` | `NeoFramework\Lock` | Locks distribuídos (Redis, PDO, `flock`, memória) e `IdempotencyMiddleware` | `neoframework/core`, `psr/cache` (sugere `ext-redis`, `ext-pdo`) |
| `packages/mailer-transports` | `neoframework/mailer-transports` | `NeoFramework\MailerTransports` | Transportes HTTP de e-mail (Resend, Postmark, Mailgun, Brevo, AWS SES) e failover/round-robin | `neoframework/core`, `guzzlehttp/guzzle`, `psr/http-client` |
| `packages/notifications` | `neoframework/notifications` | `NeoFramework\Notifications` | Notificações multicanal (`mail`, `database`, `webhook`, SMS e WebPush) com filas | `neoframework/core`, `guzzlehttp/guzzle` (sugere `ext-pdo`) |
| `packages/oauth` | `neoframework/oauth` | `NeoFramework\OAuth` | OAuth2/OIDC com PKCE, TOTP 2FA, códigos de recuperação e Passkeys/WebAuthn | `neoframework/core`, `ext-openssl`, `guzzlehttp/guzzle` |
| `packages/opentelemetry` | `neoframework/opentelemetry` | `NeoFramework\OpenTelemetry` | Adapters de métricas e traces para OpenTelemetry | `neoframework/core`, `open-telemetry/api` |
| `packages/queue-amqp` | `neoframework/queue-amqp` | `NeoFramework\QueueAmqp` | Driver de filas AMQP/RabbitMQ com DLX e retry exponencial por TTL | `neoframework/core` (sugere `php-amqplib/php-amqplib`, `ext-amqp`) |
| `packages/queue-database` | `neoframework/queue-database` | `NeoFramework\QueueDatabase` | Driver de filas em PDO (`SKIP LOCKED` / SQLite), DLQ, backoff, `JobChain` e `JobBatch` | `neoframework/core`, `ext-pdo` |
| `packages/queue-sqs` | `neoframework/queue-sqs` | `NeoFramework\QueueSqs` | Driver de filas AWS SQS / LocalStack com assinatura SigV4 nativa | `neoframework/core`, `guzzlehttp/guzzle`, `psr/http-client` |
| `packages/roadrunner` | `neoframework/roadrunner` | `NeoFramework\RoadRunner` | Worker HTTP PSR-7 do RoadRunner e `SessionBridge` | `neoframework/core`, `spiral/roadrunner-http`, `nyholm/psr7` |
| `packages/search` | `neoframework/search` | `NeoFramework\Search` | Busca full-text (Meilisearch, Typesense, Elasticsearch, PostgreSQL `tsvector`, memória) | `neoframework/core`, `guzzlehttp/guzzle` (sugere `ext-pdo`) |
| `packages/serializer` | `neoframework/serializer` | `NeoFramework\Serializer` | Serialização por grupos, `#[Sensitive]`, `JsonResource`, paginação e OpenAPI 3.1 | `neoframework/core`, `psr/http-message` |
| `packages/tinker` | `neoframework/tinker` | `NeoFramework\Tinker` | REPL interativo `php neof tinker` com aliases curtos (PsySH opcional ou shell PHP) | `neoframework/core`, `adhocore/cli` (sugere `psy/psysh`) |
| `packages/webhooks` | `neoframework/webhooks` | `NeoFramework\Webhooks` | Recebimento HMAC + anti-replay e disparo assinado com histórico PDO | `neoframework/core`, `psr/cache`, `guzzlehttp/guzzle` (sugere `ext-pdo`) |
| `packages/workflow` | `neoframework/workflow` | `NeoFramework\Workflow` | Máquina de estados sobre Backed Enums, `PolicyRegistry`, eventos PSR-14 e Mermaid | `neoframework/core`, `psr/event-dispatcher` |

Consulte a documentação completa em [`docs/`](../docs) ou em [diogograciano.github.io/NeoFramework](https://diogograciano.github.io/NeoFramework/).
