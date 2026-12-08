# NeoFramework ClamAV

Adapter opcional de inspeção antivírus de uploads via daemon `clamd` (ClamAV) para o NeoFramework Core.

```bash
composer require neoframework/clamav
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Configuração do transporte (`clamd`)

`SocketClamdTransport` comunica com o `clamd` pelo protocolo `zINSTREAM` usando `stream_socket_client`, sem dependências externas e compatível com sockets TCP e Unix domain sockets.

```php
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

## Integração com `UploadService` e `UploadScannerInterface`

`ClamAvUploadScanner` implementa `NeoFramework\Core\Storage\UploadScannerInterface` e realiza a varredura sobre o arquivo temporário antes de qualquer gravação definitiva no storage.

```php
use NeoFramework\ClamAv\ClamAvUploadScanner;
use NeoFramework\ClamAv\SocketClamdTransport;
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
```

Também é possível injetá-lo diretamente no `FileStorage`:

```php
use NeoFramework\Core\FileStorage;

$storage = new FileStorage(scanner: $scanner);
```

## Fail-closed vs `failOpen` e segurança de mensagens

- **Fail-closed (`failOpen: false`, padrão):** quando o `clamd` está indisponível, retorna `ERROR` ou excede o timeout, o scanner registra o erro técnico via `LoggerInterface` e recusa o upload lançando `UploadRejectedException` com mensagem genérica segura para o cliente.
- **Fail-open (`failOpen: true`):** se houver falha de comunicação ou erro operacional no `clamd`, o scanner registra um `warning` no logger e permite o prosseguimento do upload para não interromper o serviço quando o antivírus estiver fora do ar. Arquivos em que o `clamd` reportar `FOUND` continuam sendo **sempre** recusados.
- **Sem vazamento de detalhes internos:** `UploadRejectedException` nunca expõe caminhos temporários do servidor, endereço/DSN do daemon ou o nome interno da assinatura detectada; esses detalhes são enviados apenas ao logger interno.

## Inspeção programática com `scanWithResult`

Quando precisar inspecionar o veredito completo fora do fluxo de `UploadService`:

```php
$result = $scanner->scanWithResult('/caminho/para/arquivo.pdf');

if (!$result->clean) {
    // $result->signature contém a assinatura detectada (ex.: 'Eicar-Signature')
    // $result->rawResponse contém a resposta bruta do clamd
}
```
