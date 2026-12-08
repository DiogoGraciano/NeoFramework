# Uploads e storage

O `FileStorage` abstrai discos locais e S3 (via Flysystem) e trata uploads com validação de conteúdo, limite em stream e nomes seguros.

## Armazenando uploads com segurança

```php
use NeoFramework\Core\FileStorage;
use NeoFramework\Core\Storage\{UploadRules, UploadedFiles};

$stored = (new FileStorage())->storeUploadedFile(
    UploadedFiles::get($request, 'avatar'),
    directory: 'avatars',
    rules: UploadRules::images(maxBytes: 5_000_000),
);

$stored->path;     // /public/assets/avatars/9f3c…_foto.png
$stored->mimeType; // image/png (detectado pelo conteúdo real)
$stored->size;     // bytes efetivamente lidos
```

### Proteções aplicadas automaticamente

- **Extensão pelo conteúdo:** determinada a partir do MIME detectado nos bytes reais, nunca pela extensão enviada pelo cliente. Um `.php` renomeado para `.jpg` é recusado; MIMEs desconhecidos também são recusados.
- **Nome seguro:** gerado com identificador aleatório seguido de slug sanitizado do nome original.
- **Tamanho por stream:** `getSize()` do cliente não é confiado; a leitura para imediatamente ao ultrapassar `maxBytes`, evitando consumo excessivo de memória/disco.
- **Diretório seguro:** tentativas de path traversal (`../`) são bloqueadas antes de qualquer escrita.
- **Limpeza em falha:** arquivos temporários são sempre removidos e gravações incompletas no destino são apagadas.

## Uploads aninhados (árvores multipart)

Para campos como `documentos[0][arquivo]`:

```php
use NeoFramework\Core\Storage\UploadedFiles;

$file = UploadedFiles::get($request, 'documentos.0.arquivo');
$all  = UploadedFiles::flatten($request);
// ['avatar' => UploadedFileInterface, 'documentos.0.arquivo' => UploadedFileInterface]
```

## Scanner de arquivos

Implemente `NeoFramework\Core\Storage\UploadScannerInterface` para inspecionar o arquivo temporário após a validação e antes da persistência no disco:

```php
$storage = new FileStorage(scanner: new ClamAvScanner());
```

O padrão é `NullUploadScanner`.

## Discos (`local`, `s3` e `InMemoryDisk`)

Configure o disco em `Config/storage.php`:

```php
// Config/storage.php
return [
    'disk'      => env('FILESYSTEM_DISK') ?: 'local', // 'local' ou 's3'
    'root_path' => env('FILESYSTEM_ROOT') ?: 'public/assets',
    's3'        => [
        'client' => [
            'version' => env('AWS_VERSION') ?: 'latest',
            'region'  => env('AWS_REGION', ''),
        ],
        'bucket' => env('AWS_BUCKETNAME', ''),
    ],
];
```

Para usar o disco S3, instale a dependência opcional do Flysystem S3:

```bash
composer require league/flysystem-aws-s3-v3
```

Em testes, substitua o disco por `NeoFramework\Core\Storage\InMemoryDisk` (`DiskInterface`).

## Processamento de imagens

O contrato `ImageProcessorInterface` possui implementação oficial via GD incluída no pacote: **`NeoFramework\Image\GdImageProcessor`** (requer `ext-gd` com WebP e `ext-exif`). Consulte o guia do módulo [Processamento de imagens (GD)](/modules/image).
