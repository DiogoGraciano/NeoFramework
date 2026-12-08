<?php
declare(strict_types=1);

namespace NeoFramework\Inertia\Ssr;

use GuzzleHttp\Client;
use GuzzleHttp\Psr7\Request;
use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use RuntimeException;
use Throwable;

/**
 * Gateway HTTP PSR-18 para envio do payload Inertia a um servidor SSR (ex.: Node/Bun).
 *
 * Degrada graciosamente (retornando `null`) em falhas de rede, status 4xx/5xx ou
 * JSON inválido, salvo quando `$throwOnError` for `true`.
 */
final readonly class HttpSsrGateway implements SsrGatewayInterface
{
    private ClientInterface $client;

    public function __construct(
        private string $url = 'http://127.0.0.1:13714/render',
        ?ClientInterface $client = null,
        private bool $throwOnError = false,
        float $timeout = 2.0,
    ) {
        if ($this->url === '') {
            throw new InvalidArgumentException('SSR gateway URL cannot be empty.');
        }

        if ($timeout <= 0.0) {
            throw new InvalidArgumentException('SSR gateway timeout must be greater than zero.');
        }

        $this->client = $client ?? new Client([
            'timeout' => $timeout,
            'http_errors' => false,
        ]);
    }

    /**
     * @param array<string, mixed> $page
     */
    public function dispatch(array $page): ?SsrResponse
    {
        try {
            $payload = json_encode($page, JSON_THROW_ON_ERROR);
            $request = new Request(
                'POST',
                $this->url,
                [
                    'Content-Type' => 'application/json',
                    'Accept' => 'application/json',
                ],
                $payload,
            );

            $response = $this->client->sendRequest($request);
            $status = $response->getStatusCode();
            if ($status < 200 || $status >= 300) {
                throw new RuntimeException("SSR gateway returned HTTP {$status}.");
            }

            $stream = $response->getBody();
            if ($stream->isSeekable()) {
                $stream->rewind();
            }

            $decoded = json_decode((string) $stream, true, 512, JSON_THROW_ON_ERROR);
            if (!is_array($decoded) || !isset($decoded['body']) || !is_string($decoded['body'])) {
                throw new RuntimeException('Invalid SSR response payload: missing string "body".');
            }

            $head = $this->extractHead($decoded['head'] ?? '');

            return new SsrResponse($head, $decoded['body']);
        } catch (Throwable $exception) {
            if ($this->throwOnError) {
                throw $exception;
            }

            return null;
        }
    }

    private function extractHead(mixed $head): string
    {
        if (is_string($head)) {
            return $head;
        }

        if (is_array($head)) {
            $lines = [];
            foreach ($head as $line) {
                if (!is_string($line)) {
                    throw new RuntimeException('Invalid SSR response payload: "head" array must contain strings.');
                }
                $lines[] = $line;
            }

            return implode("\n", $lines);
        }

        throw new RuntimeException('Invalid SSR response payload: "head" must be a string or list of strings.');
    }
}
