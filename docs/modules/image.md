# Processamento de imagens (GD)

`NeoFramework\Image\GdImageProcessor` implementa `NeoFramework\Core\Storage\ImageProcessorInterface` para redimensionamento seguro, correção de orientação EXIF e conversão para **WebP**.

## Requisitos

- Extensão PHP `ext-gd` compilada com suporte a WebP
- Extensão PHP `ext-exif` (para correção de orientação em JPEGs)

## Uso

```php
use NeoFramework\Image\GdImageProcessor;

$processor = new GdImageProcessor(quality: 82);

$webpStream = $processor->process(
    stream: $uploadedFile->getStream(),
    maxWidth: 1920,
    maxHeight: 1080,
);
```

## Comportamento e segurança

- Aceita imagens **JPEG**, **PNG**, **GIF** e **WebP**.
- Corrige automaticamente a rotação/espelhamento baseado na tag EXIF de arquivos JPEG.
- Preserva a proporção original ao limitar `maxWidth` e `maxHeight` (sem ampliar imagens menores).
- Reencoda sempre a saída como **WebP**, descartando metadados EXIF (como coordenadas GPS) e qualquer payload não visual embutido no arquivo original.

> [!NOTE]
> A biblioteca GD decodifica a imagem inteira em memória. Combine `GdImageProcessor` com limites adequados em `UploadRules::images(maxBytes: ...)` antes de processar o upload.
