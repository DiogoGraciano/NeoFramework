<?php
declare(strict_types=1);

namespace NeoFramework\ClamAv\Tests;

use InvalidArgumentException;
use NeoFramework\ClamAv\ClamAvException;
use NeoFramework\ClamAv\SocketClamdTransport;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class SocketClamdTransportTest extends TestCase
{
    private string $tempDir;

    /** @var list<array{process: resource, pipes: array<int, resource>}> */
    private array $servers = [];

    protected function setUp(): void
    {
        $this->tempDir = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'neof-clamd-sock-' . bin2hex(random_bytes(8));
        mkdir($this->tempDir, 0755, true);
    }

    protected function tearDown(): void
    {
        foreach ($this->servers as $server) {
            foreach ($server['pipes'] as $pipe) {
                if (is_resource($pipe)) {
                    @fclose($pipe);
                }
            }

            if (is_resource($server['process'])) {
                @proc_terminate($server['process']);
                @proc_close($server['process']);
            }
        }
        $this->servers = [];

        if (is_dir($this->tempDir)) {
            $files = glob($this->tempDir . DIRECTORY_SEPARATOR . '*');
            if (is_array($files)) {
                foreach ($files as $file) {
                    if (!is_dir($file)) {
                        @unlink($file);
                    }
                }
            }
            @rmdir($this->tempDir);
        }
    }

    public function testBuildsExpectedTcpAndUnixDsns(): void
    {
        self::assertSame('tcp://127.0.0.1:3310', (new SocketClamdTransport())->dsn);
        self::assertSame('tcp://clamav.internal:3311', SocketClamdTransport::tcp('clamav.internal', 3311)->dsn);
        self::assertSame('tcp://[::1]:3310', SocketClamdTransport::tcp('::1')->dsn);
        self::assertSame('unix:///var/run/clamav/clamd.ctl', SocketClamdTransport::unix('/var/run/clamav/clamd.ctl')->dsn);
        self::assertSame('unix:///var/run/clamav/clamd.ctl', SocketClamdTransport::unix('unix:///var/run/clamav/clamd.ctl')->dsn);
    }

    #[DataProvider('invalidConfigurationProvider')]
    public function testRejectsInvalidConfiguration(callable $factory): void
    {
        $this->expectException(InvalidArgumentException::class);
        $factory();
    }

    /** @return iterable<string, array{0: callable(): SocketClamdTransport}> */
    public static function invalidConfigurationProvider(): iterable
    {
        yield 'unsupported scheme' => [static fn (): SocketClamdTransport => new SocketClamdTransport('http://127.0.0.1:3310')];
        yield 'empty tcp target' => [static fn (): SocketClamdTransport => new SocketClamdTransport('tcp://')];
        yield 'empty unix target' => [static fn (): SocketClamdTransport => new SocketClamdTransport('unix://')];
        yield 'zero timeout' => [static fn (): SocketClamdTransport => new SocketClamdTransport('tcp://127.0.0.1:3310', 0.0)];
        yield 'infinite timeout' => [static fn (): SocketClamdTransport => new SocketClamdTransport('tcp://127.0.0.1:3310', INF)];
        yield 'zero chunk size' => [static fn (): SocketClamdTransport => new SocketClamdTransport('tcp://127.0.0.1:3310', 5.0, 0)];
        yield 'empty tcp host' => [static fn (): SocketClamdTransport => SocketClamdTransport::tcp('   ')];
        yield 'invalid tcp port low' => [static fn (): SocketClamdTransport => SocketClamdTransport::tcp('127.0.0.1', 0)];
        yield 'invalid tcp port high' => [static fn (): SocketClamdTransport => SocketClamdTransport::tcp('127.0.0.1', 65536)];
        yield 'empty unix path' => [static fn (): SocketClamdTransport => SocketClamdTransport::unix('')];
    }

    public function testPingVersionAndInstreamOverRealTcpSocketWithMultiChunkFraming(): void
    {
        $dsn = $this->startMockClamdServer('tcp://127.0.0.1:0');
        $transport = new SocketClamdTransport($dsn, timeoutSeconds: 2.0, chunkSize: 4);

        self::assertTrue($transport->ping());
        self::assertSame('ClamAV 1.4.2/27500', $transport->version());

        $cleanFile = $this->createTempFile('conteudo-limpo-multi-chunk');
        self::assertSame('stream: OK', $transport->scanStream($cleanFile));

        $infectedFile = $this->createTempFile('prefixo-EICAR-sufixo');
        self::assertSame('stream: Eicar-Signature FOUND', $transport->scanStream($infectedFile));

        $emptyFile = $this->createTempFile('');
        self::assertSame('stream: OK', $transport->scanStream($emptyFile));
    }

    public function testPingVersionAndInstreamOverRealUnixSocket(): void
    {
        $socketPath = $this->tempDir . DIRECTORY_SEPARATOR . 'clamd.sock';
        $dsn = $this->startMockClamdServer('unix://' . $socketPath);
        $transport = SocketClamdTransport::unix($socketPath, timeoutSeconds: 2.0, chunkSize: 8);

        self::assertSame($dsn, $transport->dsn);
        self::assertTrue($transport->ping());
        self::assertSame('ClamAV 1.4.2/27500', $transport->version());

        $infectedFile = $this->createTempFile('payload-com-EICAR-no-meio');
        self::assertSame('stream: Eicar-Signature FOUND', $transport->scanStream($infectedFile));
    }

    public function testPingReturnsFalseWhenDaemonRepliesUnexpectedly(): void
    {
        $dsn = $this->startMockClamdServer('tcp://127.0.0.1:0', pingReply: "ERROR\0");
        $transport = new SocketClamdTransport($dsn, timeoutSeconds: 2.0);

        self::assertFalse($transport->ping());
    }

    public function testThrowsOnSocketReadTimeoutAndPingReturnsFalse(): void
    {
        $dsn = $this->startMockClamdServer('tcp://127.0.0.1:0', delayUs: 400_000);
        $transport = new SocketClamdTransport($dsn, timeoutSeconds: 0.08);
        $file = $this->createTempFile('abc');

        self::assertFalse($transport->ping());

        $this->expectException(ClamAvException::class);
        $transport->scanStream($file);
    }

    public function testHandlesUnreachableDaemonAndMissingFile(): void
    {
        $probe = stream_socket_server('tcp://127.0.0.1:0', $errno, $errstr);
        self::assertIsResource($probe);
        $closedAddress = stream_socket_get_name($probe, false);
        fclose($probe);
        self::assertIsString($closedAddress);

        $transport = new SocketClamdTransport('tcp://' . $closedAddress, timeoutSeconds: 0.5);
        $file = $this->createTempFile('abc');

        self::assertFalse($transport->ping());

        try {
            $transport->version();
            self::fail('version() deveria lançar ClamAvException quando o socket está fechado.');
        } catch (ClamAvException) {
        }

        try {
            $transport->scanStream($file);
            self::fail('scanStream() deveria lançar ClamAvException quando o socket está fechado.');
        } catch (ClamAvException) {
        }

        $this->expectException(ClamAvException::class);
        $transport->scanStream($this->tempDir . DIRECTORY_SEPARATOR . 'inexistente.bin');
    }

    private function createTempFile(string $contents): string
    {
        $path = $this->tempDir . DIRECTORY_SEPARATOR . 'sample-' . bin2hex(random_bytes(4)) . '.bin';
        file_put_contents($path, $contents);

        return $path;
    }

    private function startMockClamdServer(string $bindDsn, string $pingReply = "PONG\0", int $delayUs = 0): string
    {
        $script = <<<'PHP'
$bind = $argv[1];
$pingReply = base64_decode($argv[2], true);
$delayUs = (int) $argv[3];

$server = stream_socket_server($bind, $errno, $errstr);
if ($server === false) {
    fwrite(STDERR, "Failed to bind $bind: [$errno] $errstr\n");
    exit(1);
}

$name = stream_socket_get_name($server, false);
$readyDsn = str_starts_with($bind, 'unix://') ? $bind : 'tcp://' . $name;
fwrite(STDOUT, $readyDsn . "\n");
fflush(STDOUT);

stream_set_blocking($server, false);
stream_set_blocking(STDIN, false);

$readExact = static function ($conn, int $len): string {
    $buffer = '';
    while (strlen($buffer) < $len) {
        $part = fread($conn, $len - strlen($buffer));
        if ($part === false || $part === '') {
            break;
        }
        $buffer .= $part;
    }
    return $buffer;
};

$deadline = microtime(true) + 10.0;
while (microtime(true) < $deadline) {
    $read = [$server, STDIN];
    $write = null;
    $except = null;
    $changed = @stream_select($read, $write, $except, 1);
    if ($changed === false || $changed === 0) {
        continue;
    }

    if (in_array(STDIN, $read, true)) {
        $in = fread(STDIN, 1);
        if ($in === false || $in === '') {
            break;
        }
    }

    if (!in_array($server, $read, true)) {
        continue;
    }

    $conn = @stream_socket_accept($server, 0);
    if (!is_resource($conn)) {
        continue;
    }

    stream_set_blocking($conn, true);

    $command = '';
    while (!feof($conn)) {
        $byte = fread($conn, 1);
        if ($byte === false || $byte === '' || $byte === "\0") {
            break;
        }
        $command .= $byte;
    }

    if ($delayUs > 0) {
        usleep($delayUs);
    }

    if ($command === 'zPING') {
        fwrite($conn, $pingReply);
    } elseif ($command === 'zVERSION') {
        fwrite($conn, "ClamAV 1.4.2/27500\0");
    } elseif ($command === 'zINSTREAM') {
        $payload = '';
        while (true) {
            $header = $readExact($conn, 4);
            if (strlen($header) < 4) {
                break;
            }
            $unpacked = unpack('Nlen', $header);
            $chunkLen = $unpacked['len'];
            if ($chunkLen === 0) {
                break;
            }
            $payload .= $readExact($conn, $chunkLen);
        }

        $reply = str_contains($payload, 'EICAR')
            ? "stream: Eicar-Signature FOUND\0"
            : "stream: OK\0";
        fwrite($conn, $reply);
    } else {
        fwrite($conn, "UNKNOWN COMMAND\0");
    }

    fclose($conn);
}

fclose($server);
PHP;

        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];

        $process = proc_open(
            [PHP_BINARY, '-r', $script, $bindDsn, base64_encode($pingReply), (string) $delayUs],
            $descriptors,
            $pipes,
        );

        self::assertIsResource($process);

        stream_set_timeout($pipes[1], 3);
        $line = fgets($pipes[1]);
        if ($line === false) {
            $stderr = stream_get_contents($pipes[2]);
            proc_terminate($process);
            proc_close($process);
            self::fail('Mock clamd server failed to start: ' . ($stderr ?: 'no output'));
        }

        $this->servers[] = ['process' => $process, 'pipes' => $pipes];

        return trim($line);
    }
}
