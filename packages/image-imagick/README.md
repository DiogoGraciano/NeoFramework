# NeoFramework Image Imagick

Adapter opcional de processamento de imagens via `ext-imagick` para o NeoFramework Core.

```bash
composer require neoframework/image-imagick
```

O Composer verifica automaticamente a presença da extensão PHP `ext-imagick` (vinculada ao ImageMagick com suporte aos codecs desejados, como WebP, AVIF e HEIC/HEIF).

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Recursos

`ImagickImageProcessor` implementa `NeoFramework\Core\Storage\ImageProcessorInterface` com foco em segurança e formatos modernos:

- **Entradas aceitas:** JPEG, PNG, GIF, WebP, AVIF e HEIC (`image/heic`).
- **Saída WebP ou AVIF:** reencoda sempre para `'webp'` (padrão) ou `'avif'`, com qualidade configurável (`0..100`).
- **Remoção de metadados (EXIF/GPS/IPTC/ICC):** corrige a orientação (`autoOrient()`) e executa `stripImage()` e reencode completo, mesmo quando a imagem já cabe nas dimensões máximas — eliminando geolocalização EXIF e qualquer payload não-pixel embutido.
- **Proteção contra pixel bombs:** consulta cabeçalho e dimensões via `Imagick::pingImageBlob()` **antes** de decodificar os pixels na memória, bloqueando imagens que ultrapassem `$maxPixels` (padrão `50_000_000`).
- **Redimensionamento proporcional:** reduz proporcionalmente para caber em `$maxWidth` x `$maxHeight` sem nunca ampliar imagens menores.

## Uso direto

```php
use NeoFramework\ImageImagick\ImagickImageProcessor;

// Saída padrão em WebP (qualidade 82)
$webpProcessor = new ImagickImageProcessor(quality: 82);
$webpStream = $webpProcessor->process($uploadedFile->getStream(), maxWidth: 1920, maxHeight: 1080);

// Saída em AVIF com limite customizado de pixels
$avifProcessor = new ImagickImageProcessor(
    quality: 70,
    maxPixels: 25_000_000,
    outputFormat: 'avif',
);
$avifStream = $avifProcessor->process($uploadedFile->getStream(), maxWidth: 1600, maxHeight: 1600);
```

## Uso com `UploadService`

```php
use NeoFramework\Core\Storage\FilePersister;
use NeoFramework\Core\Storage\InMemoryDisk;
use NeoFramework\Core\Storage\NullUploadScanner;
use NeoFramework\Core\Storage\UploadRules;
use NeoFramework\Core\Storage\UploadService;
use NeoFramework\Core\Storage\UploadValidator;
use NeoFramework\ImageImagick\ImagickImageProcessor;

$uploads = new UploadService(
    validator: new UploadValidator(),
    persister: new FilePersister(new InMemoryDisk(), 'public/assets'),
    scanner: new NullUploadScanner(),
    imageProcessor: new ImagickImageProcessor(quality: 82, outputFormat: 'webp'),
);

$stored = $uploads->storeUploadedFile(
    file: $uploadedFile,
    directory: 'avatars',
    rules: UploadRules::images(maxBytes: 10_000_000),
    maxWidth: 1024,
    maxHeight: 1024,
);
```
