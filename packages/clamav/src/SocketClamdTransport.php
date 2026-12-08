<?php
declare(strict_types=1);

namespace NeoFramework\ClamAv;

use InvalidArgumentException;

/**
 * Transporte socket (TCP ou Unix domain socket) para o daemon clamd usando o protocolo zINSTREAM.
 */
final readonly class SocketClamdTransport implements ClamdTransportInterface
{
    public string $dsn;
    public float $timeoutSeconds;

    /** @var int<1, max> */
    public int $chunkSize;

    public function __construct(
        string $dsn = 'tcp://127.0.0.1:3310',
        float $timeoutSeconds = 5.0,
        int $chunkSize = 8192,
    ) {
        $normalized = trim($dsn);
        if (!self::isSupportedDsn($normalized)) {
            throw new InvalidArgumentException('DSN inválido para clamd; informe um endereço tcp:// ou unix://.');
        }

        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0.0) {
            throw new InvalidArgumentException('O timeout de conexão com o clamd deve ser positivo.');
        }

        if ($chunkSize < 1) {
            throw new InvalidArgumentException('O tamanho de chunk do clamd deve ser positivo.');
        }

        $this->dsn = $normalized;
        $this->timeoutSeconds = $timeoutSeconds;
        $this->chunkSize = $chunkSize;
    }

    public static function tcp(
        string $host = '127.0.0.1',
        int $port = 3310,
        float $timeoutSeconds = 5.0,
        int $chunkSize = 8192,
    ): self {
        $trimmedHost = trim($host);
        if ($trimmedHost === '') {
            throw new InvalidArgumentException('O host TCP do clamd não pode estar vazio.');
        }

        if ($port < 1 || $port > 65535) {
            throw new InvalidArgumentException('A porta TCP do clamd deve estar entre 1 e 65535.');
        }

        if (str_contains($trimmedHost, ':') && !str_starts_with($trimmedHost, '[')) {
            $trimmedHost = '[' . $trimmedHost . ']';
        }

        return new self(sprintf('tcp://%s:%d', $trimmedHost, $port), $timeoutSeconds, $chunkSize);
    }

    public static function unix(
        string $socketPath,
        float $timeoutSeconds = 5.0,
        int $chunkSize = 8192,
    ): self {
        $trimmedPath = trim($socketPath);
        if ($trimmedPath === '') {
            throw new InvalidArgumentException('O caminho do socket Unix do clamd não pode estar vazio.');
        }

        $dsn = str_starts_with($trimmedPath, 'unix://') ? $trimmedPath : 'unix://' . $trimmedPath;

        return new self($dsn, $timeoutSeconds, $chunkSize);
    }

    public function ping(): bool
    {
        try {
            $socket = $this->openSocket();

            try {
                $this->writeAll($socket, "zPING\0");

                return $this->readResponse($socket) === 'PONG';
            } finally {
                if (is_resource($socket)) {
                    @fclose($socket);
                }
            }
        } catch (ClamAvException) {
            return false;
        }
    }

    public function version(): string
    {
        $socket = $this->openSocket();

        try {
            $this->writeAll($socket, "zVERSION\0");

            return $this->readResponse($socket);
        } finally {
            if (is_resource($socket)) {
                @fclose($socket);
            }
        }
    }

    public function scanStream(string $filePath): string
    {
        if ($filePath === '' || !is_file($filePath) || !is_readable($filePath)) {
            throw new ClamAvException('O arquivo informado para escaneamento não existe ou não pode ser lido.');
        }

        $handle = @fopen($filePath, 'rb');
        if ($handle === false) {
            throw new ClamAvException('Não foi possível abrir o arquivo para transmissão ao clamd.');
        }

        try {
            $socket = $this->openSocket();

            try {
                $this->writeAll($socket, "zINSTREAM\0");

                while (!feof($handle)) {
                    $chunk = fread($handle, $this->chunkSize);
                    if ($chunk === false) {
                        throw new ClamAvException('Falha durante a leitura do arquivo para envio ao clamd.');
                    }

                    $length = strlen($chunk);
                    if ($length === 0) {
                        continue;
                    }

                    $this->writeAll($socket, pack('N', $length) . $chunk);
                }

                $this->writeAll($socket, "\0\0\0\0");

                return $this->readResponse($socket);
            } finally {
                if (is_resource($socket)) {
                    @fclose($socket);
                }
            }
        } finally {
            if (is_resource($handle)) {
                @fclose($handle);
            }
        }
    }

    private static function isSupportedDsn(string $dsn): bool
    {
        if (str_starts_with($dsn, 'tcp://')) {
            return strlen($dsn) > strlen('tcp://');
        }

        if (str_starts_with($dsn, 'unix://')) {
            return strlen($dsn) > strlen('unix://');
        }

        return false;
    }

    /** @return resource */
    private function openSocket()
    {
        $errno = 0;
        $errstr = '';
        $socket = @stream_socket_client($this->dsn, $errno, $errstr, $this->timeoutSeconds);

        if ($socket === false) {
            $reason = $errstr !== '' ? $errstr : 'erro desconhecido';
            throw new ClamAvException(sprintf('Não foi possível conectar ao daemon clamd (%s): [%d] %s', $this->dsn, $errno, $reason));
        }

        $seconds = (int) floor($this->timeoutSeconds);
        $microseconds = (int) round(($this->timeoutSeconds - $seconds) * 1_000_000);
        if ($microseconds >= 1_000_000) {
            ++$seconds;
            $microseconds -= 1_000_000;
        }
        if ($seconds === 0 && $microseconds === 0) {
            $microseconds = 1;
        }

        stream_set_timeout($socket, $seconds, $microseconds);

        return $socket;
    }

    /** @param resource $socket */
    private function writeAll($socket, string $buffer): void
    {
        $total = strlen($buffer);
        $written = 0;

        while ($written < $total) {
            $payload = $written === 0 ? $buffer : substr($buffer, $written);
            $bytes = @fwrite($socket, $payload);

            if ($bytes === false || $bytes === 0) {
                $meta = stream_get_meta_data($socket);
                if ($meta['timed_out']) {
                    throw new ClamAvException('Tempo esgotado ao enviar dados para o daemon clamd.');
                }

                throw new ClamAvException('Falha ao gravar dados no socket do daemon clamd.');
            }

            $written += $bytes;
        }
    }

    /** @param resource $socket */
    private function readResponse($socket): string
    {
        $response = '';

        while (!feof($socket)) {
            $chunk = @fread($socket, 1024);
            if ($chunk === false) {
                $meta = stream_get_meta_data($socket);
                if ($meta['timed_out']) {
                    throw new ClamAvException('Tempo esgotado ao aguardar resposta do daemon clamd.');
                }

                throw new ClamAvException('Falha ao ler resposta do daemon clamd.');
            }

            if ($chunk === '') {
                $meta = stream_get_meta_data($socket);
                if ($meta['timed_out']) {
                    throw new ClamAvException('Tempo esgotado ao aguardar resposta do daemon clamd.');
                }

                break;
            }

            $nullPosition = strpos($chunk, "\0");
            if ($nullPosition !== false) {
                $response .= substr($chunk, 0, $nullPosition);
                break;
            }

            $response .= $chunk;
        }

        $trimmed = trim($response);
        if ($trimmed === '') {
            throw new ClamAvException('Resposta vazia recebida do daemon clamd.');
        }

        return $trimmed;
    }
}
