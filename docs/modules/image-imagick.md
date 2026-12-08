# Processamento de imagens (Imagick)

`NeoFramework\ImageImagick\ImagickImageProcessor` implementa `NeoFramework\Core\Storage\ImageProcessorInterface` sobre `ext-imagick` para redimensionamento seguro, correção de orientação EXIF, remoção de metadados, proteção contra *pixel bombs* e saída em **WebP** ou **AVIF**.

## Instalação

```bash
composer require neoframework/image-imagick
```

O Composer verifica automaticamente a presença da extensão PHP `ext-imagick` durante a instalação. Certifique-se de que a biblioteca ImageMagick instalada no ambiente possua suporte aos codecs desejados (como WebP, AVIF e HEIC/HEIF).

## Uso direto e com `UploadService`

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Storage\FilePersister;
use NeoFramework\Core\Storage\InMemoryDisk;
use NeoFramework\Core\Storage\NullUploadScanner;
use NeoFramework\Core\Storage\UploadRules;
use NeoFramework\Core\Storage\UploadService;
use NeoFramework\Core\Storage\UploadValidator;
use NeoFramework\ImageImagick\ImagickImageProcessor;

// Saída padrão em WebP (qualidade 82, limite de 50_000_000 pixels)
$webpProcessor = new ImagickImageProcessor(quality: 82);

$webpStream = $webpProcessor->process(
    source: $uploadedFile->getStream(),
    maxWidth: 1920,
    maxHeight: 1080,
);

// Saída em AVIF com limite customizado de pixels
$avifProcessor = new ImagickImageProcessor(
    quality: 70,
    maxPixels: 25_000_000,
    outputFormat: 'avif',
);

// Integração com UploadService:
$uploads = new UploadService(
    validator: new UploadValidator(),
    persister: new FilePersister(new InMemoryDisk(), 'public/assets'),
    scanner: new NullUploadScanner(),
    imageProcessor: $webpProcessor,
);

$stored = $uploads->storeUploadedFile(
    file: $uploadedFile,
    directory: 'avatars',
    rules: UploadRules::images(maxBytes: 10_000_000),
    maxWidth: 1024,
    maxHeight: 1024,
);
```

Parâmetros de `ImagickImageProcessor`:

- `quality` (`int = 82`): qualidade de compressão entre `0` e `100`.
- `maxPixels` (`int = 50_000_000`): quantidade máxima de pixels (`width * height`) permitida antes da decodificação.
- `outputFormat` (`string = 'webp'`): `'webp'` ou `'avif'`.
- `driver` (`?ImagickDriverInterface = null`): abstração de driver (usa `NativeImagickDriver` por padrão, permitindo substituição por fakes em testes).

## Comportamento e segurança

- **Formatos aceitos:** **JPEG**, **PNG**, **GIF**, **WebP**, **AVIF** e **HEIC** (`image/heic`).
- **Proteção contra pixel bombs:** `NativeImagickDriver::ping()` consulta cabeçalho e dimensões via `Imagick::pingImageBlob()` **antes** de decodificar os pixels em memória, rejeitando imagens acima de `maxPixels`.
- **Remoção de metadados:** executa `autoOrient()`, `stripImage()` e reencode completo mesmo quando a imagem já cabe em `maxWidth` x `maxHeight`, descartando tags EXIF (como coordenadas GPS), IPTC, perfis ICC e payloads não visuais embutidos.
- **Redimensionamento proporcional e multi-frame:** consolida frames (`coalesceImages()`) quando há múltiplos quadros (ex.: GIF animado) e preserva a proporção original sem ampliar imagens menores.
- **Gerenciamento de memória:** `NativeImagickDriver` libera os recursos nativos do ImageMagick (`clear()` e `destroy()`) em blocos `finally`.

> [!NOTE]
> Para ambientes que utilizam apenas `ext-gd` + `ext-exif` (sem suporte a AVIF/HEIC ou proteção pré-decodificação via `pingImageBlob()`), veja [Processamento de imagens (GD)](/modules/image). Consulte também [Uploads e storage](/reference/uploads).
