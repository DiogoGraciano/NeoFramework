# Antivírus ClamAV

O módulo `NeoFramework\ClamAv` integra a varredura antivírus do daemon **ClamAV (`clamd`)** ao pipeline de uploads do NeoFramework Core via sockets TCP ou Unix domain socket usando o protocolo `zINSTREAM`, sem dependências externas.

## Instalação

```bash
composer require neoframework/clamav
```

## Configuração do transporte (`SocketClamdTransport`)

`SocketClamdTransport` implementa `ClamdTransportInterface` usando `stream_socket_client` sobre `tcp://` ou `unix://`:

```php
<?php
declare(strict_types=1);

use NeoFramework\ClamAv\SocketClamdTransport;

// Via TCP (padrão: tcp://127.0.0.1:3310)
$tcp = SocketClamdTransport::tcp(
    host: 'clamav',
    port: 3310,
    timeoutSeconds: 5.0,
    chunkSize: 8192,
);

// Via Unix socket local
$unix = SocketClamdTransport::unix('/var/run/clamav/clamd.ctl');

// Ou diretamente por DSN:
$dsn = new SocketClamdTransport('tcp://127.0.0.1:3310');

if ($tcp->ping()) {
    $version = $tcp->version();
}
```

## Integração com `UploadService` e `FileStorage`

`ClamAvUploadScanner` implementa `NeoFramework\Core\Storage\UploadScannerInterface` e inspeciona o arquivo temporário em streaming antes da gravação definitiva no disco de destino:

```php
<?php
declare(strict_types=1);

use NeoFramework\ClamAv\ClamAvUploadScanner;
use NeoFramework\ClamAv\SocketClamdTransport;
use NeoFramework\Core\FileStorage;
use NeoFramework\Core\Storage\FilePersister;
use NeoFramework\Core\Storage\UploadRules;
use NeoFramework\Core\Storage\UploadService;
use NeoFramework\Core\Storage\UploadValidator;

$scanner = new ClamAvUploadScanner(
    transport: SocketClamdTransport::tcp('127.0.0.1', 3310),
    logger: $logger, // Psr\Log\LoggerInterface (opcional)
    failOpen: false, // fail-closed por padrão
    skipMimeTypes: [], // ex.: ['text/plain'] para pular tipos específicos
);

$uploads = new UploadService(
    validator: new UploadValidator(),
    persister: new FilePersister($disk, 'public/uploads'),
    scanner: $scanner,
);

$stored = $uploads->storeUploadedFile($uploadedFile, 'documentos', UploadRules::documents());

// Ou diretamente via FileStorage:
$storage = new FileStorage(scanner: $scanner);
```

## Fail-closed vs `failOpen` e segurança de mensagens

- **Fail-closed (`failOpen: false`, padrão):** se o `clamd` estiver indisponível, exceder `timeoutSeconds` ou retornar resposta inválida/`ERROR`, o scanner registra o erro técnico no `LoggerInterface` e recusa o upload lançando `NeoFramework\Core\Storage\UploadRejectedException`.
- **Fail-open (`failOpen: true`):** em falhas operacionais ou de comunicação com o `clamd`, o scanner registra um `warning` no logger e permite prosseguir com o upload. Arquivos em que o `clamd` reportar `FOUND` continuam sendo **sempre** recusados.
- **Zero vazamento de detalhes internos:** `UploadRejectedException` retorna apenas uma mensagem genérica segura para o cliente e nunca expõe caminhos temporários do servidor, endereço/DSN do daemon ou o nome da assinatura detectada; esses detalhes são enviados somente ao logger interno.

> [!NOTE]
> `skipMimeTypes` normaliza os MIME types em minúsculas ignorando parâmetros após `;` (ex.: `text/plain; charset=utf-8` casa com `'text/plain'`).

## Inspeção programática com `scanWithResult`

Quando precisar consultar o veredito completo fora do `UploadService` ou `FileStorage`, use `scanWithResult()`:

```php
use NeoFramework\ClamAv\ClamAvException;

try {
    $result = $scanner->scanWithResult('/caminho/para/arquivo.pdf');

    if (!$result->clean) {
        // $result->signature contém a assinatura detectada (ex.: 'Eicar-Signature')
        // $result->rawResponse contém a resposta bruta do clamd
    }
} catch (ClamAvException $e) {
    // Falha de leitura do arquivo, transporte ou resposta malformada do daemon
}
```

Veja também [Uploads e storage](/reference/uploads) para regras de validação de MIME, limites em stream e configuração de discos.
