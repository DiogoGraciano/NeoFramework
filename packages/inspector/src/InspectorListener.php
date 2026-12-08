<?php
declare(strict_types=1);

namespace NeoFramework\Inspector;

use InvalidArgumentException;
use NeoFramework\Core\Events\CacheAccessed;
use NeoFramework\Core\Events\ExceptionRaised;
use NeoFramework\Core\Events\JobFailed;
use NeoFramework\Core\Events\JobProcessed;
use NeoFramework\Core\Events\JobProcessing;
use NeoFramework\Core\Events\LoginFailed;
use NeoFramework\Core\Events\LoginThrottled;
use NeoFramework\Core\Events\QueryExecuted;
use NeoFramework\Core\Events\RequestReceived;
use NeoFramework\Core\Events\ResponseCreated;
use NeoFramework\Core\Events\UserAuthenticated;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Routing\RouteDefinition;
use NeoFramework\Core\Support\Id;
use NeoFramework\Inspector\Middleware\InspectorMiddleware;
use Psr\Http\Message\ServerRequestInterface;
use Throwable;

/**
 * PSR-14 invokable listener that captures Core lifecycle events into an EntryStoreInterface.
 */
final class InspectorListener
{
    public const string SCOPE_KEY = InspectorMiddleware::SCOPE_KEY;

    public function __construct(
        private readonly EntryStoreInterface $store,
        private readonly float $slowQueryThresholdMs = 100.0,
        private readonly PayloadRedactor $redactor = new PayloadRedactor(),
        private bool $enabled = true,
    ) {
        if ($this->slowQueryThresholdMs < 0.0) {
            throw new InvalidArgumentException('Slow query threshold must be non-negative.');
        }
    }

    public function isEnabled(): bool
    {
        return $this->enabled;
    }

    public function enable(): void
    {
        $this->enabled = true;
    }

    public function disable(): void
    {
        $this->enabled = false;
    }

    public function setEnabled(bool $enabled): void
    {
        $this->enabled = $enabled;
    }

    public function __invoke(object $event): void
    {
        if (!$this->enabled) {
            return;
        }

        match (true) {
            $event instanceof RequestReceived => $this->onRequestReceived($event),
            $event instanceof ResponseCreated => $this->onResponseCreated($event),
            $event instanceof QueryExecuted => $this->onQueryExecuted($event),
            $event instanceof CacheAccessed => $this->onCacheAccessed($event),
            $event instanceof JobProcessing => $this->onJobProcessing($event),
            $event instanceof JobProcessed => $this->onJobProcessed($event),
            $event instanceof JobFailed => $this->onJobFailed($event),
            $event instanceof ExceptionRaised => $this->onExceptionRaised($event),
            $event instanceof UserAuthenticated => $this->onUserAuthenticated($event),
            $event instanceof LoginFailed => $this->onLoginFailed($event),
            $event instanceof LoginThrottled => $this->onLoginThrottled($event),
            default => null,
        };
    }

    /**
     * Records a custom inspection entry (e.g., Mail or HttpClient).
     *
     * @param array<string,mixed> $payload
     * @param list<string>        $tags
     */
    public function recordEvent(
        EntryType $type,
        string $summary,
        array $payload = [],
        ?float $durationMs = null,
        ?string $status = null,
        array $tags = [],
        ?string $batchId = null,
    ): ?InspectorEntry {
        if (!$this->enabled) {
            return null;
        }

        return $this->persist(
            type: $type,
            summary: $summary,
            payload: $payload,
            durationMs: $durationMs,
            status: $status,
            tags: $tags,
            batchId: $batchId,
        );
    }

    private function onRequestReceived(RequestReceived $event): void
    {
        $method = strtoupper($event->method());
        $path = $event->path();

        $this->persist(
            type: EntryType::Request,
            summary: $method . ' ' . $path,
            payload: [
                'requestId' => $event->requestId,
                'method' => $method,
                'path' => $path,
                'query' => self::extractQueryParams($event->request),
                'headers' => $event->request->getHeaders(),
            ],
            durationMs: null,
            status: 'received',
            tags: ['http', strtolower($method)],
            batchId: $this->resolveBatchId($event->requestId !== '' ? $event->requestId : null),
        );
    }

    private function onResponseCreated(ResponseCreated $event): void
    {
        $method = strtoupper($event->request->getMethod());
        $path = $event->request->getUri()->getPath();
        $status = $event->status();
        $route = self::resolveRoute($event->request);

        $tags = ['http', 'response', strtolower($method), 'status:' . $status];
        if ($status >= 500) {
            $tags[] = 'error';
        } elseif ($status >= 400) {
            $tags[] = 'client-error';
        }

        $this->persist(
            type: EntryType::Request,
            summary: $method . ' ' . $path,
            payload: [
                'method' => $method,
                'path' => $path,
                'route' => $route,
                'status' => $status,
                'durationMs' => $event->durationMs,
                'query' => self::extractQueryParams($event->request),
                'headers' => $event->request->getHeaders(),
                'responseHeaders' => $event->response->getHeaders(),
            ],
            durationMs: $event->durationMs,
            status: (string) $status,
            tags: $tags,
            batchId: $this->resolveBatchId(self::requestBatchFallback($event->request)),
        );
    }

    private function onQueryExecuted(QueryExecuted $event): void
    {
        $summary = trim((string) preg_replace('/\s+/', ' ', $event->sql));
        $tags = ['query'];
        if ($event->connection !== null && $event->connection !== '') {
            $tags[] = 'connection:' . $event->connection;
        }
        if ($event->durationMs >= $this->slowQueryThresholdMs) {
            $tags[] = 'slow';
        }

        $this->persist(
            type: EntryType::Query,
            summary: $summary,
            payload: [
                'sql' => $event->sql,
                'durationMs' => $event->durationMs,
                'connection' => $event->connection,
            ],
            durationMs: $event->durationMs,
            status: 'ok',
            tags: $tags,
        );
    }

    private function onCacheAccessed(CacheAccessed $event): void
    {
        $result = $event->hit ? 'hit' : 'miss';

        $this->persist(
            type: EntryType::Cache,
            summary: 'cache ' . $result,
            payload: [
                'hit' => $event->hit,
            ],
            durationMs: null,
            status: $result,
            tags: ['cache', $result],
        );
    }

    private function onJobProcessing(JobProcessing $event): void
    {
        $jobClass = $event->jobClass();

        $this->persist(
            type: EntryType::Job,
            summary: $jobClass . ' [' . $event->queue . ']',
            payload: [
                'jobId' => $event->job->getId(),
                'class' => $jobClass,
                'queue' => $event->queue,
                'attempts' => $event->job->getAttempts(),
                'args' => $event->job->getArgs(),
            ],
            durationMs: null,
            status: 'processing',
            tags: ['job', 'processing', 'queue:' . $event->queue],
        );
    }

    private function onJobProcessed(JobProcessed $event): void
    {
        $jobClass = $event->jobClass();

        $this->persist(
            type: EntryType::Job,
            summary: $jobClass . ' [' . $event->queue . ']',
            payload: [
                'jobId' => $event->job->getId(),
                'class' => $jobClass,
                'queue' => $event->queue,
                'attempts' => $event->job->getAttempts(),
                'durationMs' => $event->durationMs,
            ],
            durationMs: $event->durationMs,
            status: 'processed',
            tags: ['job', 'processed', 'queue:' . $event->queue],
        );
    }

    private function onJobFailed(JobFailed $event): void
    {
        $jobClass = $event->jobClass();

        $this->persist(
            type: EntryType::Job,
            summary: $jobClass . ' [' . $event->queue . ']: ' . $event->exception->getMessage(),
            payload: [
                'jobId' => $event->job->getId(),
                'class' => $jobClass,
                'queue' => $event->queue,
                'attempts' => $event->job->getAttempts(),
                'willRetry' => $event->willRetry,
                'durationMs' => $event->durationMs,
                'exception' => $event->exception::class,
                'message' => $event->exception->getMessage(),
                'file' => $event->exception->getFile(),
                'line' => $event->exception->getLine(),
            ],
            durationMs: $event->durationMs,
            status: 'failed',
            tags: ['job', 'failed', 'queue:' . $event->queue, $event->willRetry ? 'will-retry' : 'exhausted'],
        );
    }

    private function onExceptionRaised(ExceptionRaised $event): void
    {
        $this->persist(
            type: EntryType::Exception,
            summary: $event->exception::class . ': ' . $event->exception->getMessage(),
            payload: [
                'exception' => $event->exception::class,
                'message' => $event->exception->getMessage(),
                'code' => $event->exception->getCode(),
                'file' => $event->exception->getFile(),
                'line' => $event->exception->getLine(),
                'status' => $event->status,
                'method' => strtoupper($event->request->getMethod()),
                'path' => $event->request->getUri()->getPath(),
                'trace' => self::formatTrace($event->exception),
            ],
            durationMs: null,
            status: (string) $event->status,
            tags: ['exception', 'status:' . $event->status],
            batchId: $this->resolveBatchId(self::requestBatchFallback($event->request)),
        );
    }

    private function onUserAuthenticated(UserAuthenticated $event): void
    {
        $identityId = $event->identity->id();

        $this->persist(
            type: EntryType::Auth,
            summary: 'authenticated [' . $event->guard . '] ' . $identityId,
            payload: [
                'event' => 'authenticated',
                'identityId' => $identityId,
                'guard' => $event->guard,
            ],
            durationMs: null,
            status: 'authenticated',
            tags: ['auth', 'authenticated', 'guard:' . $event->guard],
        );
    }

    private function onLoginFailed(LoginFailed $event): void
    {
        $this->persist(
            type: EntryType::Auth,
            summary: 'login_failed ' . $event->identifier,
            payload: [
                'event' => 'login_failed',
                'identifier' => $event->identifier,
                'ip' => $event->ip,
            ],
            durationMs: null,
            status: 'failed',
            tags: ['auth', 'login_failed'],
        );
    }

    private function onLoginThrottled(LoginThrottled $event): void
    {
        $this->persist(
            type: EntryType::Auth,
            summary: 'login_throttled [' . $event->dimension . '] ' . $event->identifier,
            payload: [
                'event' => 'login_throttled',
                'identifier' => $event->identifier,
                'ip' => $event->ip,
                'dimension' => $event->dimension,
                'retryAfter' => $event->retryAfter,
            ],
            durationMs: null,
            status: 'throttled',
            tags: ['auth', 'throttled', 'dimension:' . $event->dimension],
        );
    }

    /**
     * @param array<string,mixed> $payload
     * @param list<string>        $tags
     */
    private function persist(
        EntryType $type,
        string $summary,
        array $payload,
        ?float $durationMs,
        ?string $status,
        array $tags,
        ?string $batchId = null,
    ): InspectorEntry {
        $normalizedTags = array_values(array_unique(array_map(
            static fn (mixed $tag): string => (string) $tag,
            $tags,
        )));

        if (
            $type === EntryType::Query
            && $durationMs !== null
            && $durationMs >= $this->slowQueryThresholdMs
            && !in_array('slow', $normalizedTags, true)
        ) {
            $normalizedTags[] = 'slow';
        }

        $redactedPayload = [];
        foreach ($this->redactor->redact($payload) as $key => $value) {
            $redactedPayload[(string) $key] = $value;
        }

        $entry = new InspectorEntry(
            id: Id::randomHex(16),
            batchId: $batchId !== null && $batchId !== '' ? $batchId : $this->resolveBatchId(),
            type: $type,
            summary: $summary,
            durationMs: $durationMs,
            status: $status,
            payload: $redactedPayload,
            tags: $normalizedTags,
            recordedAt: microtime(true),
        );

        $this->store->record($entry);

        return $entry;
    }

    private function resolveBatchId(?string $fallback = null): string
    {
        $scope = RequestScopeContext::current();
        if ($scope !== null) {
            $scopedBatchId = $scope->get(self::SCOPE_KEY);
            if (is_string($scopedBatchId) && $scopedBatchId !== '') {
                return $scopedBatchId;
            }

            $requestId = $scope->get('neoframework.request_id');
            $resolved = is_string($requestId) && $requestId !== ''
                ? $requestId
                : ($fallback !== null && $fallback !== '' ? $fallback : Id::randomHex(16));

            $scope->set(self::SCOPE_KEY, $resolved);

            return $resolved;
        }

        return $fallback !== null && $fallback !== '' ? $fallback : Id::randomHex(16);
    }

    private static function requestBatchFallback(ServerRequestInterface $request): ?string
    {
        $attr = $request->getAttribute(InspectorMiddleware::ATTRIBUTE_NAME);

        return is_string($attr) && $attr !== '' ? $attr : null;
    }

    /**
     * @return array<array-key,mixed>
     */
    private static function extractQueryParams(ServerRequestInterface $request): array
    {
        $query = $request->getQueryParams();
        if ($query !== []) {
            return $query;
        }

        $rawQuery = $request->getUri()->getQuery();
        if ($rawQuery === '') {
            return [];
        }

        $parsed = [];
        parse_str($rawQuery, $parsed);

        return $parsed;
    }

    private static function resolveRoute(ServerRequestInterface $request): ?string
    {
        $route = RequestScopeContext::current()?->get(RequestAttributes::ROUTE)
            ?? $request->getAttribute(RequestAttributes::ROUTE);

        if (!$route instanceof RouteDefinition) {
            return null;
        }

        return $route->name ?? $route->path;
    }

    /**
     * @return list<array{file:string,line:int,call:string}>
     */
    private static function formatTrace(Throwable $exception, int $limit = 10): array
    {
        $frames = [];
        foreach (array_slice($exception->getTrace(), 0, $limit) as $frame) {
            $class = isset($frame['class']) ? (string) $frame['class'] . ($frame['type'] ?? '::') : '';
            $function = isset($frame['function']) ? (string) $frame['function'] : '';

            $frames[] = [
                'file' => isset($frame['file']) ? (string) $frame['file'] : '[internal]',
                'line' => isset($frame['line']) ? (int) $frame['line'] : 0,
                'call' => $class . $function,
            ];
        }

        return $frames;
    }
}
