# Módulos oficiais

Cada módulo oficial do NeoFramework é publicado como um pacote independente no Packagist. Ao instalar via `composer require`, o Composer resolve e instala automaticamente o pacote e todas as dependências e extensões PHP necessárias.

Todos os pacotes funcionam tanto com `neoframework/core` quanto com o pacote guarda-chuva `neoframework/neoframework`.

## Infraestrutura, HTTP e Segurança

| Módulo | Pacote Composer | Namespace | Guia |
|---|---|---|---|
| **Lock e Idempotência** | `composer require neoframework/lock` | `NeoFramework\Lock` | [Lock e Idempotência](/modules/lock) |
| **Internacionalização (i18n)** | `composer require neoframework/i18n` | `NeoFramework\I18n` | [Internacionalização](/modules/i18n) |
| **Cliente HTTP** | `composer require neoframework/http-client` | `NeoFramework\HttpClient` | [Cliente HTTP](/modules/http-client) |
| **Feature Flags** | `composer require neoframework/features` | `NeoFramework\Features` | [Feature Flags](/modules/features) |
| **OAuth2, 2FA e Passkeys** | `composer require neoframework/oauth` | `NeoFramework\OAuth` | [OAuth, 2FA e WebAuthn](/modules/oauth) |
| **Webhooks** | `composer require neoframework/webhooks` | `NeoFramework\Webhooks` | [Webhooks](/modules/webhooks) |
| **ClamAV Upload Scanner** | `composer require neoframework/clamav` | `NeoFramework\ClamAv` | [Antivírus ClamAV](/modules/clamav) |

## Comunicação, Filas e Fluxos

| Módulo | Pacote Composer | Namespace | Guia |
|---|---|---|---|
| **Notificações** | `composer require neoframework/notifications` | `NeoFramework\Notifications` | [Notificações](/modules/notifications) |
| **Transportes HTTP de E-mail** | `composer require neoframework/mailer-transports` | `NeoFramework\MailerTransports` | [Transportes de E-mail](/modules/mailer-transports) |
| **Queue Database (PDO)** | `composer require neoframework/queue-database` | `NeoFramework\QueueDatabase` | [Filas em Banco (PDO)](/modules/queue-database) |
| **Queue AMQP / RabbitMQ** | `composer require neoframework/queue-amqp` | `NeoFramework\QueueAmqp` | [Filas AMQP](/modules/queue-amqp) |
| **Queue AWS SQS** | `composer require neoframework/queue-sqs` | `NeoFramework\QueueSqs` | [Filas AWS SQS](/modules/queue-sqs) |
| **Workflow / Estados** | `composer require neoframework/workflow` | `NeoFramework\Workflow` | [Workflow](/modules/workflow) |

## Tempo Real, Frontend, Busca e Serialização

| Módulo | Pacote Composer | Namespace | Guia |
|---|---|---|---|
| **Broadcasting (SSE/Mercure/WS)** | `composer require neoframework/broadcast` | `NeoFramework\Broadcast` | [Broadcasting](/modules/broadcast) |
| **Inertia.js** | `composer require neoframework/inertia` | `NeoFramework\Inertia` | [Inertia.js](/modules/inertia) |
| **Busca Full-Text** | `composer require neoframework/search` | `NeoFramework\Search` | [Busca Full-Text](/modules/search) |
| **Serializer e API Resources** | `composer require neoframework/serializer` | `NeoFramework\Serializer` | [Serializer](/modules/serializer) |

## Mídia, Runtimes, Observabilidade e DX

| Módulo | Pacote Composer | Namespace | Guia |
|---|---|---|---|
| **Imagens (GD)** | `composer require neoframework/image-gd` | `NeoFramework\Image` | [Processamento de imagens (GD)](/modules/image) |
| **Imagens (Imagick)** | `composer require neoframework/image-imagick` | `NeoFramework\ImageImagick` | [Processamento de imagens (Imagick)](/modules/image-imagick) |
| **OpenTelemetry** | `composer require neoframework/opentelemetry` | `NeoFramework\OpenTelemetry` | [OpenTelemetry](/modules/opentelemetry) |
| **Inspector (Observabilidade)** | `composer require neoframework/inspector` | `NeoFramework\Inspector` | [Inspector](/modules/inspector) |
| **RoadRunner** | `composer require neoframework/roadrunner` | `NeoFramework\RoadRunner` | [RoadRunner](/modules/roadrunner) |
| **Tinker (REPL)** | `composer require neoframework/tinker` | `NeoFramework\Tinker` | [Tinker (REPL)](/modules/tinker) |

Além dos pacotes dedicados acima, recursos embutidos no Core dependem de SDKs externos opcionais:

- **Disco S3 (`FileStorage`):** `composer require league/flysystem-aws-s3-v3` (veja [Uploads e Storage](/reference/uploads#discos-local-s3-e-inmemorydisk))
- **Workerman (`WorkermanWorker`):** `composer require workerman/workerman` (veja [Runtimes persistentes](/operations/runtimes#workerman))
