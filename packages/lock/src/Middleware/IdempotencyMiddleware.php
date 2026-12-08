<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Middleware;

use InvalidArgumentException;
use NeoFramework\Core\Http\StringStream;
use NeoFramework\Core\Response;
use NeoFramework\Lock\LockFactoryInterface;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * Middleware PSR-15 de idempotência para métodos HTTP mutáveis.
 *
 * Usa `LockFactoryInterface` para impedir execução simultânea da mesma chave e
 * `CacheItemPoolInterface` para reproduzir respostas concluídas quando o
 * fingerprint `(method, uri, body)` coincide.
 */
final readonly class IdempotencyMiddleware implements MiddlewareInterface
{
    /** @var list<string> */
    private const SAFE_METHODS = ['GET', 'HEAD', 'OPTIONS'];

    public function __construct(
        private CacheItemPoolInterface $cache,
        private LockFactoryInterface $locks,
        private int $ttlSeconds = 86400,
        private int $lockTtlSeconds = 30,
        private string $headerName = 'Idempotency-Key',
        private bool $requireKey = false,
        private string $cachePrefix = 'neoframework_idempotency_',
    ) {
        if ($this->ttlSeconds < 1) {
            throw new InvalidArgumentException('Idempotency cache TTL must be at least 1 second.');
        }
        if ($this->lockTtlSeconds < 1) {
            throw new InvalidArgumentException('Idempotency lock TTL must be at least 1 second.');
        }
        if ($this->headerName === '') {
            throw new InvalidArgumentException('Idempotency header name cannot be empty.');
        }
        if ($this->cachePrefix === '' || strpbrk($this->cachePrefix, '{}()/\\@:') !== false) {
            throw new InvalidArgumentException('Idempotency cache prefix contains characters reserved by PSR-6.');
        }
    }

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $method = strtoupper($request->getMethod());
        if (in_array($method, self::SAFE_METHODS, true)) {
            return $handler->handle($request);
        }

        $idempotencyKey = trim($request->getHeaderLine($this->headerName));
        if ($idempotencyKey === '') {
            if ($this->requireKey) {
                return $this->problemResponse(
                    400,
                    'Idempotency Key Required',
                    "The {$this->headerName} header is required for {$method} requests.",
                    $request,
                );
            }

            return $handler->handle($request);
        }

        $keyHash = hash('sha256', $idempotencyKey);
        $cacheKey = $this->cachePrefix . $keyHash;
        $fingerprint = $this->fingerprint($request, $method);

        $cachedResponse = $this->resolveCachedResponse($cacheKey, $fingerprint, $request);
        if ($cachedResponse !== null) {
            return $cachedResponse;
        }

        $lock = $this->locks->lock('idempotency:' . $keyHash, $this->lockTtlSeconds);
        if (!$lock->acquire()) {
            return $this->problemResponse(
                409,
                'Request In Flight',
                'A request with this idempotency key is currently being processed.',
                $request,
            );
        }

        try {
            // Revalida o cache após adquirir o lock para o caso de a primeira
            // requisição ter concluído entre a leitura inicial e a aquisição.
            $cachedResponse = $this->resolveCachedResponse($cacheKey, $fingerprint, $request);
            if ($cachedResponse !== null) {
                return $cachedResponse;
            }

            $response = $handler->handle($request);
            $bodyContent = $this->extractResponseBody($response);
            if (!$response->getBody()->isSeekable()) {
                $response = $response->withBody(new StringStream($bodyContent));
            }

            $item = $this->cache->getItem($cacheKey);
            $item->set([
                'fingerprint' => $fingerprint,
                'status' => $response->getStatusCode(),
                'reason' => $response->getReasonPhrase(),
                'headers' => $response->getHeaders(),
                'body' => $bodyContent,
            ])->expiresAfter($this->ttlSeconds);
            $this->cache->save($item);

            return $response;
        } finally {
            $lock->release();
        }
    }

    private function resolveCachedResponse(string $cacheKey, string $fingerprint, ServerRequestInterface $request): ?ResponseInterface
    {
        $item = $this->cache->getItem($cacheKey);
        if (!$item->isHit()) {
            return null;
        }

        /** @var mixed $record */
        $record = $item->get();
        if (
            !is_array($record)
            || !isset($record['fingerprint'], $record['status'], $record['headers'], $record['body'])
            || !is_string($record['fingerprint'])
            || !is_int($record['status'])
            || !is_array($record['headers'])
            || !is_string($record['body'])
        ) {
            return null;
        }

        if (!hash_equals($record['fingerprint'], $fingerprint)) {
            return $this->problemResponse(
                409,
                'Idempotency Key Conflict',
                'The idempotency key has already been used with a different request payload.',
                $request,
            );
        }

        /** @var array<string, string|list<string>> $headers */
        $headers = $record['headers'];
        $reason = isset($record['reason']) && is_string($record['reason']) && $record['reason'] !== ''
            ? $record['reason']
            : null;

        return (new Response(
            $record['status'],
            $headers,
            $record['body'],
            reason: $reason,
        ))->withHeader('Idempotency-Replayed', 'true');
    }

    private function fingerprint(ServerRequestInterface $request, string $method): string
    {
        $body = $request->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $bodyContents = $body->getContents();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        $encoded = json_encode([
            'method' => $method,
            'uri' => base64_encode((string) $request->getUri()),
            'body' => base64_encode($bodyContents),
        ], JSON_THROW_ON_ERROR);

        return hash('sha256', $encoded);
    }

    private function extractResponseBody(ResponseInterface $response): string
    {
        $body = $response->getBody();
        if ($body->isSeekable()) {
            $body->rewind();
        }
        $contents = $body->getContents();
        if ($body->isSeekable()) {
            $body->rewind();
        }

        return $contents;
    }

    private function problemResponse(int $status, string $title, string $detail, ServerRequestInterface $request): ResponseInterface
    {
        return Response::fromJson([
            'type' => 'about:blank',
            'title' => $title,
            'status' => $status,
            'detail' => $detail,
            'instance' => $request->getUri()->getPath(),
        ], $status)->withHeader('Content-Type', 'application/problem+json');
    }
}
