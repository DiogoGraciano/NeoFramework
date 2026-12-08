# Módulos oficiais

Todos os módulos oficiais já vêm incluídos ao instalar `neoframework/neoframework`. Nenhuma dependência externa é imposta ao projeto enquanto você não utilizar o respectivo adapter.

| Módulo | Namespace | Dependência adicional (somente quando usado) |
|---|---|---|
| [BR Support](/modules/br-support) | `NeoFramework\BrSupport` | Nenhuma (PHP puro) |
| [Image GD](/modules/image) | `NeoFramework\Image` | Extensões PHP `ext-gd` (com WebP) e `ext-exif` |
| [OpenTelemetry](/modules/opentelemetry) | `NeoFramework\OpenTelemetry` | `composer require open-telemetry/api` |
| [RoadRunner](/modules/roadrunner) | `NeoFramework\RoadRunner` | `composer require spiral/roadrunner-http nyholm/psr7` |

Além disso, o disco **S3** do [`FileStorage`](/reference/uploads#discos-local-s3-e-inmemorydisk) requer apenas `composer require league/flysystem-aws-s3-v3` quando ativado.
