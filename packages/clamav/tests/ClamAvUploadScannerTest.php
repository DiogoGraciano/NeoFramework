<?php
declare(strict_types=1);

namespace NeoFramework\ClamAv\Tests;

use GuzzleHttp\Psr7\UploadedFile;
use GuzzleHttp\Psr7\Utils;
use NeoFramework\ClamAv\ClamAvException;
use NeoFramework\ClamAv\ClamAvUploadScanner;
use NeoFramework\ClamAv\ClamdTransportInterface;
use NeoFramework\Core\Storage\FilePersister;
use NeoFramework\Core\Storage\InMemoryDisk;
use NeoFramework\Core\Storage\UploadRejectedException;
use NeoFramework\Core\Storage\UploadRules;
use NeoFramework\Core\Storage\UploadService;
use NeoFramework\Core\Storage\UploadValidator;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Stringable;

final class ClamAvUploadScannerTest extends TestCase
{
    private string $tempDir;

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neof-clamav-test-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        if (!is_dir($this->tempDir)) {
            return;
        }

        $files = glob($this->tempDir . DIRECTORY_SEPARATOR . '*');
        if (is_array($files)) {
            foreach ($files as $file) {
                if (is_file($file)) {
                    @chmod($file, 0644);
                    @unlink($file);
                }
            }
        }

        @rmdir($this->tempDir);
    }

    #[DataProvider('cleanResponsesProvider')]
    public function testAllowsCleanFilesAndParsesCleanScanResult(string $daemonReply): void
    {
        $path = $this->createTempFile('documento limpo');
        $transport = new FakeClamdTransport(scanReply: $daemonReply);
        $logger = new SpyLogger();
        $scanner = new ClamAvUploadScanner($transport, $logger);

        $scanner->scan($path, 'text/plain');
        $result = $scanner->scanWithResult($path);

        self::assertSame([$path, $path], $transport->scannedPaths);
        self::assertTrue($result->clean);
        self::assertNull($result->signature);
        self::assertSame(trim(str_replace("\0", '', $daemonReply)), $result->rawResponse);
        self::assertSame([], $logger->records);
    }

    /** @return iterable<string, array{0: string}> */
    public static function cleanResponsesProvider(): iterable
    {
        yield 'stream ok' => ['stream: OK'];
        yield 'stream ok with nul' => ["stream: OK\0"];
        yield 'bare ok' => ['OK'];
        yield 'path prefix ok' => ['/tmp/upload.bin: OK'];
    }

    #[DataProvider('infectedResponsesProvider')]
    public function testRejectsInfectedFilesWithoutLeakingServerPathOrSignature(string $daemonReply, string $expectedSignature): void
    {
        $path = $this->createTempFile('conteudo suspeito');
        $transport = new FakeClamdTransport(scanReply: $daemonReply);
        $logger = new SpyLogger();
        $scanner = new ClamAvUploadScanner($transport, $logger);

        $result = $scanner->scanWithResult($path);
        self::assertFalse($result->clean);
        self::assertSame($expectedSignature, $result->signature);

        try {
            $scanner->scan($path, 'application/pdf');
            self::fail('Era esperado que o scanner rejeitasse o arquivo infectado.');
        } catch (UploadRejectedException $exception) {
            self::assertSame('O arquivo enviado foi recusado pela verificação de segurança.', $exception->getMessage());
            self::assertStringNotContainsString($path, $exception->getMessage());
            self::assertStringNotContainsString(basename($path), $exception->getMessage());
            self::assertStringNotContainsString($expectedSignature, $exception->getMessage());
            self::assertNull($exception->getPrevious());
        }

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame($expectedSignature, $logger->records[0]['context']['signature']);
        self::assertSame('application/pdf', $logger->records[0]['context']['mime_type']);
        self::assertArrayNotHasKey('path', $logger->records[0]['context']);
    }

    /** @return iterable<string, array{0: string, 1: string}> */
    public static function infectedResponsesProvider(): iterable
    {
        yield 'eicar' => ['stream: Eicar-Signature FOUND', 'Eicar-Signature'];
        yield 'win test with nul' => ["stream: Win.Test.EICAR_HDB-1 FOUND\0", 'Win.Test.EICAR_HDB-1'];
        yield 'signature with colon' => ['stream: PUA:Macro.Exploit FOUND', 'PUA:Macro.Exploit'];
        yield 'bare found' => ['Custom.Malware.Test FOUND', 'Custom.Malware.Test'];
    }

    public function testSkipsScanningWhenMimeTypeIsInSkipList(): void
    {
        $path = $this->createTempFile('plain text');
        $transport = new FakeClamdTransport(scanException: new ClamAvException('daemon offline'));
        $scanner = new ClamAvUploadScanner(
            transport: $transport,
            failOpen: false,
            skipMimeTypes: [' TEXT/PLAIN ', 'application/json'],
        );

        $scanner->scan($path, 'text/plain; charset=utf-8');

        self::assertSame([], $transport->scannedPaths);
    }

    #[DataProvider('failureRepliesAndExceptionsProvider')]
    public function testFailsClosedByDefaultWhenTransportOrDaemonFails(?string $reply, ?ClamAvException $exception): void
    {
        $path = $this->createTempFile('payload');
        $transport = new FakeClamdTransport(scanReply: $reply ?? 'stream: OK', scanException: $exception);
        $logger = new SpyLogger();
        $scanner = new ClamAvUploadScanner($transport, $logger, failOpen: false);

        try {
            $scanner->scan($path, 'image/png');
            self::fail('Modo fail-closed deveria recusar o upload.');
        } catch (UploadRejectedException $rejected) {
            self::assertSame('Não foi possível verificar a segurança do arquivo enviado.', $rejected->getMessage());
            self::assertStringNotContainsString($path, $rejected->getMessage());
            self::assertStringNotContainsString('tcp://', $rejected->getMessage());
            self::assertStringNotContainsString('ERROR', $rejected->getMessage());
            self::assertNull($rejected->getPrevious());
        }

        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
        self::assertSame('image/png', $logger->records[0]['context']['mime_type']);
        self::assertNotEmpty($logger->records[0]['context']['error']);
    }

    /** @return iterable<string, array{0: ?string, 1: ?ClamAvException}> */
    public static function failureRepliesAndExceptionsProvider(): iterable
    {
        yield 'transport exception' => [null, new ClamAvException('Falha de conexão com tcp://127.0.0.1:3310')];
        yield 'daemon size limit error' => ['stream: Size limit exceeded. ERROR', null];
        yield 'unknown command' => ['UNKNOWN COMMAND', null];
        yield 'empty reply' => ['', null];
        yield 'found without signature' => ['stream: FOUND', null];
    }

    #[DataProvider('failureRepliesAndExceptionsProvider')]
    public function testFailOpenAllowsUploadOnDaemonErrorWhileStillBlockingMalware(?string $reply, ?ClamAvException $exception): void
    {
        $path = $this->createTempFile('payload');
        $transport = new FakeClamdTransport(scanReply: $reply ?? 'stream: OK', scanException: $exception);
        $logger = new SpyLogger();
        $scanner = new ClamAvUploadScanner($transport, $logger, failOpen: true);

        $scanner->scan($path, 'image/png');

        self::assertCount(1, $logger->records);
        self::assertSame('warning', $logger->records[0]['level']);
        self::assertSame('image/png', $logger->records[0]['context']['mime_type']);

        $infectedScanner = new ClamAvUploadScanner(
            new FakeClamdTransport(scanReply: 'stream: Eicar-Signature FOUND'),
            $logger,
            failOpen: true,
        );

        $this->expectException(UploadRejectedException::class);
        $this->expectExceptionMessage('O arquivo enviado foi recusado pela verificação de segurança.');
        $infectedScanner->scan($path, 'image/png');
    }

    public function testRejectsMissingOrUnreadableFilePathEvenInFailOpenMode(): void
    {
        $missingPath = $this->tempDir . DIRECTORY_SEPARATOR . 'nao-existe-' . bin2hex(random_bytes(4)) . '.bin';
        $transport = new FakeClamdTransport();
        $logger = new SpyLogger();
        $scanner = new ClamAvUploadScanner($transport, $logger, failOpen: true, skipMimeTypes: ['application/octet-stream']);

        try {
            $scanner->scan($missingPath, 'application/octet-stream');
            self::fail('Caminho inexistente deveria ser recusado.');
        } catch (UploadRejectedException $exception) {
            self::assertSame('Não foi possível verificar a segurança do arquivo enviado.', $exception->getMessage());
            self::assertStringNotContainsString($missingPath, $exception->getMessage());
        }

        self::assertSame([], $transport->scannedPaths);
        self::assertCount(1, $logger->records);
        self::assertSame('error', $logger->records[0]['level']);
    }

    public function testIntegratesWithCoreUploadServiceBeforePersistingToDisk(): void
    {
        $png = (string) base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAYAAAAfFcSJAAAADUlEQVR42mP8z8BQDwAEhQGAhKmMIQAAAABJRU5ErkJggg==', true);
        $disk = new InMemoryDisk();
        $logger = new SpyLogger();

        $cleanScanner = new ClamAvUploadScanner(new FakeClamdTransport(scanReply: 'stream: OK'), $logger);
        $cleanUploads = new UploadService(new UploadValidator(), new FilePersister($disk, 'public/assets'), $cleanScanner);

        $stored = $cleanUploads->storeUploadedFile(
            new UploadedFile(Utils::streamFor($png), strlen($png), UPLOAD_ERR_OK, 'avatar.png', 'image/png'),
            'avatars',
            UploadRules::images(),
        );

        self::assertSame('image/png', $stored->mimeType);
        self::assertCount(1, $disk->paths());

        $infectedScanner = new ClamAvUploadScanner(new FakeClamdTransport(scanReply: 'stream: Eicar-Signature FOUND'), $logger);
        $infectedUploads = new UploadService(new UploadValidator(), new FilePersister($disk, 'public/assets'), $infectedScanner);

        try {
            $infectedUploads->storeUploadedFile(
                new UploadedFile(Utils::streamFor($png . 'EICAR'), strlen($png) + 5, UPLOAD_ERR_OK, 'malware.png', 'image/png'),
                'avatars',
                UploadRules::images(),
            );
            self::fail('Upload infectado não deveria ser persistido.');
        } catch (UploadRejectedException $exception) {
            self::assertSame('O arquivo enviado foi recusado pela verificação de segurança.', $exception->getMessage());
        }

        self::assertCount(1, $disk->paths());
    }

    private function createTempFile(string $contents): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'upload-' . bin2hex(random_bytes(4)) . '.bin';
        file_put_contents($path, $contents);

        return $path;
    }
}

final class FakeClamdTransport implements ClamdTransportInterface
{
    /** @var list<string> */
    public array $scannedPaths = [];

    public function __construct(
        private readonly string $scanReply = 'stream: OK',
        private readonly ?ClamAvException $scanException = null,
        private readonly bool $pingResult = true,
        private readonly string $versionResult = 'ClamAV 1.4.2',
    ) {
    }

    public function ping(): bool
    {
        return $this->pingResult;
    }

    public function version(): string
    {
        return $this->versionResult;
    }

    public function scanStream(string $filePath): string
    {
        $this->scannedPaths[] = $filePath;

        if ($this->scanException !== null) {
            throw $this->scanException;
        }

        return $this->scanReply;
    }
}

final class SpyLogger extends AbstractLogger
{
    /** @var list<array{level: string, message: string, context: array<mixed>}> */
    public array $records = [];

    public function log($level, string|Stringable $message, array $context = []): void
    {
        $this->records[] = [
            'level' => (string) $level,
            'message' => (string) $message,
            'context' => $context,
        ];
    }
}
