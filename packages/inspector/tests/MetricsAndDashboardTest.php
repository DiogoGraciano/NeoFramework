<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Tests;

use NeoFramework\Core\Request;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\Http\InspectorDashboardHandler;
use NeoFramework\Inspector\InspectorEntry;
use NeoFramework\Inspector\MetricsAggregator;
use NeoFramework\Inspector\Stores\InMemoryEntryStore;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ServerRequestInterface;

final class MetricsAndDashboardTest extends TestCase
{
    public function testMetricsAggregatorCalculatesPercentilesErrorRatesCacheRatiosAndSlowItems(): void
    {
        $store = new InMemoryEntryStore();

        // RequestReceived + ResponseCreated pair should deduplicate to 1 request.
        $store->record(new InspectorEntry('req-start', 'b-dedup', EntryType::Request, 'GET /fast', null, 'received', recordedAt: 100.0));
        $store->record(new InspectorEntry('req-end', 'b-dedup', EntryType::Request, 'GET /fast', 10.0, '200', recordedAt: 100.1));

        // Additional 9 completed requests (total 10 requests: durations 10..100, 2 server errors).
        $durations = [20.0, 30.0, 40.0, 50.0, 60.0, 70.0, 80.0, 90.0, 100.0];
        foreach ($durations as $index => $duration) {
            $isError = $index >= 7; // 90ms and 100ms requests return 500/503
            $status = $index === 7 ? '500' : ($index === 8 ? '503' : '200');
            $summary = $isError ? 'POST /checkout' : 'GET /catalog';

            $store->record(new InspectorEntry(
                id: 'r-' . $index,
                batchId: 'b-' . $index,
                type: EntryType::Request,
                summary: $summary,
                durationMs: $duration,
                status: $status,
                recordedAt: 110.0 + $index,
            ));
        }

        // Queries: 2 slow, 1 fast.
        $store->record(new InspectorEntry('q1', 'b-1', EntryType::Query, 'SELECT * FROM orders', 250.0, 'ok', tags: ['query', 'slow'], recordedAt: 120.0));
        $store->record(new InspectorEntry('q2', 'b-2', EntryType::Query, 'SELECT * FROM orders', 150.0, 'ok', tags: ['query', 'slow'], recordedAt: 121.0));
        $store->record(new InspectorEntry('q3', 'b-3', EntryType::Query, 'SELECT 1', 2.5, 'ok', tags: ['query'], recordedAt: 122.0));

        // Cache: 3 hits, 1 miss (75%).
        $store->record(new InspectorEntry('c1', 'b-1', EntryType::Cache, 'cache hit', null, 'hit', ['hit' => true], ['cache', 'hit'], 130.0));
        $store->record(new InspectorEntry('c2', 'b-1', EntryType::Cache, 'cache hit', null, 'hit', ['hit' => true], ['cache', 'hit'], 131.0));
        $store->record(new InspectorEntry('c3', 'b-1', EntryType::Cache, 'cache hit', null, 'hit', ['hit' => true], ['cache', 'hit'], 132.0));
        $store->record(new InspectorEntry('c4', 'b-1', EntryType::Cache, 'cache miss', null, 'miss', ['hit' => false], ['cache', 'miss'], 133.0));

        // Jobs: 1 processed, 2 failed.
        $store->record(new InspectorEntry('j1', 'b-j1', EntryType::Job, 'MailJob [default]', 15.0, 'processed', recordedAt: 140.0));
        $store->record(new InspectorEntry('j2', 'b-j2', EntryType::Job, 'InvoiceJob [default]', 35.0, 'failed', recordedAt: 141.0));
        $store->record(new InspectorEntry('j3', 'b-j3', EntryType::Job, 'SyncJob [default]', 40.0, 'failed', recordedAt: 142.0));

        // Exceptions: 2 exceptions.
        $store->record(new InspectorEntry('ex1', 'b-7', EntryType::Exception, 'RuntimeException: Payment failed', null, '500', recordedAt: 150.0));
        $store->record(new InspectorEntry('ex2', 'b-8', EntryType::Exception, 'LogicException: Bad state', null, '503', recordedAt: 151.0));

        $aggregator = new MetricsAggregator($store, slowQueryThresholdMs: 100.0);
        $snapshot = $aggregator->aggregate();

        self::assertSame(10, $snapshot->totalRequests);
        self::assertSame(2, $snapshot->errorCount);
        self::assertSame(20.0, $snapshot->errorRatePercent);
        self::assertSame(50.0, $snapshot->p50Ms);
        self::assertSame(100.0, $snapshot->p95Ms);
        self::assertSame(100.0, $snapshot->p99Ms);

        self::assertSame('POST /checkout', $snapshot->slowRoutes[0]['summary']);
        self::assertSame(2, $snapshot->slowRoutes[0]['count']);
        self::assertSame(95.0, $snapshot->slowRoutes[0]['avgDurationMs']);
        self::assertSame(100.0, $snapshot->slowRoutes[0]['maxDurationMs']);

        self::assertCount(1, $snapshot->slowQueries);
        self::assertSame('SELECT * FROM orders', $snapshot->slowQueries[0]['summary']);
        self::assertSame(2, $snapshot->slowQueries[0]['count']);
        self::assertSame(200.0, $snapshot->slowQueries[0]['avgDurationMs']);
        self::assertSame(250.0, $snapshot->slowQueries[0]['maxDurationMs']);

        self::assertSame(3, $snapshot->cacheHits);
        self::assertSame(1, $snapshot->cacheMisses);
        self::assertSame(75.0, $snapshot->cacheHitRatioPercent);
        self::assertSame(2, $snapshot->failedJobs);
        self::assertCount(2, $snapshot->recentExceptions);
        self::assertSame('ex2', $snapshot->recentExceptions[0]['id']);

        // Filter by sinceTimestamp.
        $recentOnly = $aggregator->aggregate(sinceTimestamp: 150);
        self::assertSame(0, $recentOnly->totalRequests);
        self::assertCount(2, $recentOnly->recentExceptions);
    }

    public function testDashboardHandlerIsFailClosedByDefaultAndWhenGateDenies(): void
    {
        $store = new InMemoryEntryStore();
        $store->record(new InspectorEntry('e1', 'b1', EntryType::Request, 'GET /secret', 5.0, '200'));
        $metrics = new MetricsAggregator($store);

        $defaultHandler = new InspectorDashboardHandler($store, $metrics);
        foreach ([
            '/_inspector',
            '/_inspector/',
            '/_inspector/metrics',
            '/_inspector/entries',
            '/_inspector/entries/e1',
            '/_inspector/batches/b1',
        ] as $path) {
            $response = $defaultHandler->handle(new Request('GET', $path));
            self::assertSame(403, $response->getStatusCode(), "Expected 403 for {$path} when gate is null.");
            self::assertStringContainsString('Access denied', (string) $response->getBody());
        }

        $denyingHandler = new InspectorDashboardHandler(
            store: $store,
            metrics: $metrics,
            gate: static fn (ServerRequestInterface $request): bool => $request->getHeaderLine('X-Admin') === 'allow',
        );

        $denied = $denyingHandler->handle(new Request('GET', '/_inspector/metrics'));
        self::assertSame(403, $denied->getStatusCode());

        $allowed = $denyingHandler->handle(new Request('GET', '/_inspector/metrics', ['X-Admin' => 'allow']));
        self::assertSame(200, $allowed->getStatusCode());
    }

    public function testDashboardJsonEndpointsAndXssSafeHtmlRendering(): void
    {
        $store = new InMemoryEntryStore();
        $xssSummary = '<script>alert("xss")</script>';
        $xssTag = '"><img src=x onerror=alert(1)>';
        $xssBatch = 'batch-<svg onload=alert(1)>';

        $store->record(new InspectorEntry(
            id: 'entry-1',
            batchId: $xssBatch,
            type: EntryType::Request,
            summary: $xssSummary,
            durationMs: 12.5,
            status: '200',
            payload: ['route' => $xssSummary],
            tags: [$xssTag, 'http'],
            recordedAt: 1700000000.0,
        ));
        $store->record(new InspectorEntry(
            id: 'entry-2',
            batchId: $xssBatch,
            type: EntryType::Exception,
            summary: 'Exception: ' . $xssSummary,
            durationMs: null,
            status: '500',
            tags: ['exception'],
            recordedAt: 1700000001.0,
        ));

        $handler = new InspectorDashboardHandler(
            store: $store,
            metrics: new MetricsAggregator($store),
            gate: static fn (): bool => true,
        );

        // GET /_inspector/entries with filters.
        $entriesResp = $handler->handle(new Request('GET', '/_inspector/entries?type=request&limit=10&tag=http'));
        self::assertSame(200, $entriesResp->getStatusCode());
        $entriesJson = json_decode((string) $entriesResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertCount(1, $entriesJson['entries']);
        self::assertSame('entry-1', $entriesJson['entries'][0]['id']);

        // Invalid type -> 400.
        $badType = $handler->handle(new Request('GET', '/_inspector/entries?type=invalid'));
        self::assertSame(400, $badType->getStatusCode());

        // GET /_inspector/entries/{id}.
        $singleResp = $handler->handle(new Request('GET', '/_inspector/entries/entry-1'));
        self::assertSame(200, $singleResp->getStatusCode());
        $singleJson = json_decode((string) $singleResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('entry-1', $singleJson['id']);

        $missingResp = $handler->handle(new Request('GET', '/_inspector/entries/nonexistent'));
        self::assertSame(404, $missingResp->getStatusCode());

        // GET /_inspector/batches/{batchId}.
        $batchResp = $handler->handle(new Request('GET', '/_inspector/batches/' . rawurlencode($xssBatch)));
        self::assertSame(200, $batchResp->getStatusCode());
        $batchJson = json_decode((string) $batchResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame($xssBatch, $batchJson['batchId']);
        self::assertCount(2, $batchJson['entries']);

        // GET /_inspector/metrics.
        $metricsResp = $handler->handle(new Request('GET', '/_inspector/metrics'));
        self::assertSame(200, $metricsResp->getStatusCode());
        $metricsJson = json_decode((string) $metricsResp->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(1, $metricsJson['totalRequests']);
        self::assertCount(1, $metricsJson['recentExceptions']);

        // GET /_inspector HTML dashboard is escaped against XSS.
        $htmlResp = $handler->handle(new Request('GET', '/_inspector'));
        self::assertSame(200, $htmlResp->getStatusCode());
        self::assertStringContainsString('text/html', $htmlResp->getHeaderLine('Content-Type'));
        $body = (string) $htmlResp->getBody();

        self::assertStringNotContainsString($xssSummary, $body);
        self::assertStringNotContainsString('<img src=x', $body);
        self::assertStringNotContainsString('<svg onload', $body);
        self::assertStringContainsString('&lt;script&gt;alert(&quot;xss&quot;)&lt;/script&gt;', $body);
        self::assertStringContainsString('&quot;&gt;&lt;img src=x onerror=alert(1)&gt;', $body);
    }
}
