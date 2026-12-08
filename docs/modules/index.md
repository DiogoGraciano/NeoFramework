# Módulos oficiais

Cada módulo oficial do NeoFramework é publicado como um pacote independente no Packagist. Ao instalar via `composer require`, o Composer resolve e instala automaticamente o adapter e todas as dependências/extensões necessárias — sem precisar instalar bibliotecas externas manualmente.

| Módulo | Pacote Composer | Namespace | Dependências instaladas automaticamente |
|---|---|---|---|
| [Image GD](/modules/image) | `composer require neoframework/image-gd` | `NeoFramework\Image` | Validação de `ext-gd` (com WebP) e `ext-exif` |
| [OpenTelemetry](/modules/opentelemetry) | `composer require neoframework/opentelemetry` | `NeoFramework\OpenTelemetry` | `open-telemetry/api` |
| [RoadRunner](/modules/roadrunner) | `composer require neoframework/roadrunner` | `NeoFramework\RoadRunner` | `spiral/roadrunner-http` e `nyholm/psr7` |

Todos os pacotes opcionais funcionam tanto com `neoframework/core` quanto com o pacote guarda-chuva `neoframework/neoframework`.

Além dos módulos acima, recursos embutidos no Core que dependem de SDKs opcionais:

- **Disco S3 (`FileStorage`):** `composer require league/flysystem-aws-s3-v3` (veja [Uploads e Storage](/reference/uploads#discos-local-s3-e-inmemorydisk))
- **Workerman (`WorkermanWorker`):** `composer require workerman/workerman` (veja [Runtimes persistentes](/operations/runtimes#workerman))
