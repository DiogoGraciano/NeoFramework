<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient;

use GuzzleHttp\Psr7\Request;
use JsonException;
use NeoFramework\HttpClient\Exceptions\HttpRequestException;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

/**
 * Envelope imutável de resposta HTTP sobre `ResponseInterface`.
 */
final readonly class HttpResponse
{
    public function __construct(
        private ResponseInterface $response,
        private ?RequestInterface $request = null,
    ) {
    }

    public function status(): int
    {
        return $this->response->getStatusCode();
    }

    public function ok(): bool
    {
        return $this->status() === 200;
    }

    public function successful(): bool
    {
        $status = $this->status();

        return $status >= 200 && $status < 300;
    }

    public function redirect(): bool
    {
        $status = $this->status();

        return $status >= 300 && $status < 400;
    }

    public function clientError(): bool
    {
        $status = $this->status();

        return $status >= 400 && $status < 500;
    }

    public function serverError(): bool
    {
        $status = $this->status();

        return $status >= 500 && $status < 600;
    }

    public function failed(): bool
    {
        return $this->status() >= 400;
    }

    public function body(): string
    {
        $stream = $this->response->getBody();

        if ($stream->isSeekable()) {
            $stream->rewind();
        }

        return $stream->getContents();
    }

    /**
     * Decodifica o corpo como JSON.
     *
     * @throws JsonException Quando o corpo não for JSON válido.
     */
    public function json(bool $associative = true): mixed
    {
        $body = $this->body();

        if (trim($body) === '') {
            return null;
        }

        return json_decode($body, $associative, 512, JSON_THROW_ON_ERROR);
    }

    public function header(string $name): string
    {
        return $this->response->getHeaderLine($name);
    }

    /**
     * @return string[][]
     */
    public function headers(): array
    {
        return $this->response->getHeaders();
    }

    /**
     * Lança `HttpRequestException` quando a resposta possui status de erro (>= 400).
     *
     * @throws HttpRequestException
     */
    public function throw(): self
    {
        if ($this->failed()) {
            throw new HttpRequestException(
                $this->request ?? new Request('GET', ''),
                $this->response,
            );
        }

        return $this;
    }

    public function toPsrResponse(): ResponseInterface
    {
        return $this->response;
    }
}
