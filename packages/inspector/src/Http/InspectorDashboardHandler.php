<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Http;

use NeoFramework\Core\Http\BasePath;
use NeoFramework\Core\Http\RequestAttributes;
use NeoFramework\Core\Response;
use NeoFramework\Inspector\EntryStoreInterface;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorEntry;
use NeoFramework\Inspector\MetricsAggregator;
use NeoFramework\Inspector\MetricsSnapshot;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * PSR-15 fail-closed HTTP handler serving Inspector JSON endpoints and HTML dashboard.
 */
final readonly class InspectorDashboardHandler implements RequestHandlerInterface
{
    /** @var (callable(ServerRequestInterface): bool)|null */
    private mixed $gate;
    private string $basePath;

    /**
     * @param (callable(ServerRequestInterface): bool)|null $gate
     */
    public function __construct(
        private EntryStoreInterface $store,
        private MetricsAggregator $metrics,
        ?callable $gate = null,
        string $basePath = '/_inspector',
    ) {
        $this->gate = $gate;
        $normalized = '/' . trim($basePath, '/');
        $this->basePath = $normalized === '/' ? '' : $normalized;
    }

    public function handle(ServerRequestInterface $request): ResponseInterface
    {
        // Fail-closed by default: deny access unless a gate callback explicitly authorizes the request.
        if ($this->gate === null || !($this->gate)($request)) {
            return Response::fromJson(['error' => 'Access denied'], 403);
        }

        if (strtoupper($request->getMethod()) !== 'GET') {
            return Response::fromJson(['error' => 'Method not allowed'], 405)
                ->withHeader('Allow', 'GET');
        }

        $subPath = $this->resolveSubPath($request);
        if ($subPath === null) {
            return Response::fromJson(['error' => 'Not found'], 404);
        }

        if ($subPath === '/') {
            return $this->renderDashboard($request);
        }

        if ($subPath === '/metrics') {
            $query = self::queryParams($request);
            $since = self::parseOptionalInt($query['since'] ?? null);

            return Response::fromJson($this->metrics->aggregate($since), 200);
        }

        if ($subPath === '/entries') {
            return $this->handleEntriesList($request);
        }

        if (str_starts_with($subPath, '/entries/')) {
            $id = rawurldecode(substr($subPath, strlen('/entries/')));
            if ($id === '' || str_contains($id, '/')) {
                return Response::fromJson(['error' => 'Not found'], 404);
            }

            $entry = $this->store->find($id);

            return $entry === null
                ? Response::fromJson(['error' => 'Entry not found'], 404)
                : Response::fromJson($entry, 200);
        }

        if (str_starts_with($subPath, '/batches/')) {
            $batchId = rawurldecode(substr($subPath, strlen('/batches/')));
            if ($batchId === '' || str_contains($batchId, '/')) {
                return Response::fromJson(['error' => 'Not found'], 404);
            }

            return Response::fromJson([
                'batchId' => $batchId,
                'entries' => $this->store->byBatch($batchId),
            ], 200);
        }

        return Response::fromJson(['error' => 'Not found'], 404);
    }

    private function handleEntriesList(ServerRequestInterface $request): ResponseInterface
    {
        $query = self::queryParams($request);
        $type = null;

        if (isset($query['type']) && is_string($query['type']) && $query['type'] !== '') {
            $type = EntryType::tryFrom($query['type']);
            if ($type === null) {
                return Response::fromJson(['error' => 'Invalid entry type'], 400);
            }
        }

        $limit = self::parseLimit($query['limit'] ?? null);
        $tag = isset($query['tag']) && is_string($query['tag']) && $query['tag'] !== ''
            ? $query['tag']
            : null;

        return Response::fromJson([
            'entries' => $this->store->recent($type, $limit, $tag),
        ], 200);
    }

    private function renderDashboard(ServerRequestInterface $request): ResponseInterface
    {
        $query = self::queryParams($request);
        $rawType = isset($query['type']) && is_string($query['type']) && $query['type'] !== ''
            ? $query['type']
            : null;
        $type = $rawType !== null ? EntryType::tryFrom($rawType) : null;
        $limit = self::parseLimit($query['limit'] ?? null);
        $tag = isset($query['tag']) && is_string($query['tag']) && $query['tag'] !== ''
            ? $query['tag']
            : null;

        $snapshot = $this->metrics->aggregate();
        $entries = $this->store->recent($type, $limit, $tag);
        $html = $this->buildHtml($snapshot, $entries, $type, $tag);

        return Response::fromHtml($html, 200)
            ->withHeader('X-Content-Type-Options', 'nosniff');
    }

    /**
     * @param list<InspectorEntry> $entries
     */
    private function buildHtml(
        MetricsSnapshot $snapshot,
        array $entries,
        ?EntryType $activeType,
        ?string $activeTag,
    ): string {
        $base = $this->basePath;
        $escapedBase = self::e($base === '' ? '/' : $base);

        $cards = [
            ['Requests', (string) $snapshot->totalRequests],
            ['Errors', $snapshot->errorCount . ' (' . $snapshot->errorRatePercent . '%)'],
            ['Latency p50 / p95 / p99', $snapshot->p50Ms . ' / ' . $snapshot->p95Ms . ' / ' . $snapshot->p99Ms . ' ms'],
            ['Cache Hit Ratio', $snapshot->cacheHitRatioPercent . '% (' . $snapshot->cacheHits . '/' . ($snapshot->cacheHits + $snapshot->cacheMisses) . ')'],
            ['Failed Jobs', (string) $snapshot->failedJobs],
            ['Recent Exceptions', (string) count($snapshot->recentExceptions)],
        ];

        $cardsHtml = '';
        foreach ($cards as [$label, $value]) {
            $cardsHtml .= '<div class="card"><div class="label">' . self::e($label) . '</div>'
                . '<div class="value">' . self::e($value) . '</div></div>';
        }

        $entriesRows = '';
        foreach ($entries as $entry) {
            $tagsHtml = '';
            foreach ($entry->tags as $tag) {
                $tagsHtml .= '<span class="tag">' . self::e($tag) . '</span> ';
            }

            $duration = $entry->durationMs === null ? '-' : number_format($entry->durationMs, 2) . ' ms';
            $status = $entry->status ?? '-';
            $recorded = gmdate('Y-m-d H:i:s', (int) $entry->recordedAt) . ' UTC';
            $entryUrl = self::e($base . '/entries/' . rawurlencode($entry->id));
            $batchUrl = self::e($base . '/batches/' . rawurlencode($entry->batchId));

            $entriesRows .= '<tr>'
                . '<td><a href="' . $entryUrl . '">' . self::e($entry->type->value) . '</a></td>'
                . '<td class="summary">' . self::e($entry->summary) . '</td>'
                . '<td>' . self::e($status) . '</td>'
                . '<td>' . self::e($duration) . '</td>'
                . '<td><a href="' . $batchUrl . '">' . self::e($entry->batchId) . '</a></td>'
                . '<td>' . $tagsHtml . '</td>'
                . '<td>' . self::e($recorded) . '</td>'
                . '</tr>';
        }

        if ($entriesRows === '') {
            $entriesRows = '<tr><td colspan="7" class="empty">No entries recorded.</td></tr>';
        }

        $slowRoutesRows = self::renderSlowTableRows($snapshot->slowRoutes, 'No slow routes recorded.');
        $slowQueriesRows = self::renderSlowTableRows($snapshot->slowQueries, 'No slow queries recorded.');

        $exceptionsRows = '';
        foreach ($snapshot->recentExceptions as $exception) {
            $exceptionsRows .= '<tr>'
                . '<td>' . self::e($exception['summary']) . '</td>'
                . '<td>' . self::e($exception['status'] ?? '-') . '</td>'
                . '<td>' . self::e($exception['batchId']) . '</td>'
                . '</tr>';
        }
        if ($exceptionsRows === '') {
            $exceptionsRows = '<tr><td colspan="3" class="empty">No exceptions recorded.</td></tr>';
        }

        $filterInfo = '';
        if ($activeType !== null || $activeTag !== null) {
            $parts = [];
            if ($activeType !== null) {
                $parts[] = 'type=' . $activeType->value;
            }
            if ($activeTag !== null) {
                $parts[] = 'tag=' . $activeTag;
            }
            $filterInfo = '<p class="filter">Active filters: ' . self::e(implode(', ', $parts)) . '</p>';
        }

        $metricsLink = self::e($base . '/metrics');
        $entriesLink = self::e($base . '/entries');

        return <<<HTML
<!DOCTYPE html>
<html lang="en">
<head>
<meta charset="utf-8">
<meta name="viewport" content="width=device-width, initial-scale=1">
<title>NeoFramework Inspector</title>
<style>
body{margin:0;padding:24px;font-family:system-ui,-apple-system,sans-serif;background:#0f172a;color:#e2e8f0}
h1,h2{margin:0 0 12px;font-weight:600}
h1{font-size:22px}
h2{font-size:16px;margin-top:24px;color:#cbd5e1}
a{color:#38bdf8;text-decoration:none}
a:hover{text-decoration:underline}
.nav{margin-bottom:18px;font-size:13px;color:#94a3b8}
.nav a{margin-right:12px}
.grid{display:grid;grid-template-columns:repeat(auto-fit,minmax(190px,1fr));gap:12px;margin-bottom:20px}
.card{background:#1e293b;border:1px solid #334155;border-radius:8px;padding:12px 14px}
.label{font-size:12px;color:#94a3b8;margin-bottom:4px}
.value{font-size:18px;font-weight:600;color:#f8fafc}
table{width:100%;border-collapse:collapse;background:#1e293b;border:1px solid #334155;border-radius:8px;overflow:hidden;font-size:13px}
th,td{text-align:left;padding:8px 10px;border-bottom:1px solid #334155;vertical-align:top}
th{background:#0b1220;color:#94a3b8;font-weight:600}
.summary{max-width:420px;word-break:break-word}
.tag{display:inline-block;background:#334155;color:#e2e8f0;padding:1px 6px;border-radius:4px;font-size:11px}
.empty{color:#64748b;text-align:center;padding:14px}
.filter{color:#fbbf24;font-size:13px}
.split{display:grid;grid-template-columns:repeat(auto-fit,minmax(320px,1fr));gap:16px}
</style>
</head>
<body>
<h1>NeoFramework Inspector</h1>
<div class="nav">
  <a href="{$escapedBase}">Dashboard</a>
  <a href="{$metricsLink}">Metrics JSON</a>
  <a href="{$entriesLink}">Entries JSON</a>
</div>
{$filterInfo}
<div class="grid">{$cardsHtml}</div>
<div class="split">
  <div>
    <h2>Slow Routes</h2>
    <table><thead><tr><th>Route / Summary</th><th>Count</th><th>Avg</th><th>Max</th></tr></thead><tbody>{$slowRoutesRows}</tbody></table>
  </div>
  <div>
    <h2>Slow Queries</h2>
    <table><thead><tr><th>SQL</th><th>Count</th><th>Avg</th><th>Max</th></tr></thead><tbody>{$slowQueriesRows}</tbody></table>
  </div>
</div>
<h2>Recent Exceptions</h2>
<table><thead><tr><th>Exception</th><th>Status</th><th>Batch</th></tr></thead><tbody>{$exceptionsRows}</tbody></table>
<h2>Recent Entries</h2>
<table>
<thead><tr><th>Type</th><th>Summary</th><th>Status</th><th>Duration</th><th>Batch</th><th>Tags</th><th>Recorded At</th></tr></thead>
<tbody>{$entriesRows}</tbody>
</table>
</body>
</html>
HTML;
    }

    /**
     * @param list<array{summary:string,count:int,avgDurationMs:float,maxDurationMs:float}> $items
     */
    private static function renderSlowTableRows(array $items, string $emptyMessage): string
    {
        if ($items === []) {
            return '<tr><td colspan="4" class="empty">' . self::e($emptyMessage) . '</td></tr>';
        }

        $rows = '';
        foreach ($items as $item) {
            $rows .= '<tr>'
                . '<td class="summary">' . self::e($item['summary']) . '</td>'
                . '<td>' . self::e((string) $item['count']) . '</td>'
                . '<td>' . self::e(number_format($item['avgDurationMs'], 2) . ' ms') . '</td>'
                . '<td>' . self::e(number_format($item['maxDurationMs'], 2) . ' ms') . '</td>'
                . '</tr>';
        }

        return $rows;
    }

    private function resolveSubPath(ServerRequestInterface $request): ?string
    {
        $rawPath = $request->getUri()->getPath();
        $appBasePath = $request->getAttribute(RequestAttributes::BASE_PATH, '');
        $path = BasePath::strip($rawPath, is_string($appBasePath) ? $appBasePath : '');
        $trimmed = rtrim($path, '/');
        if ($trimmed === '') {
            $trimmed = '/';
        }

        if ($this->basePath === '') {
            return $trimmed;
        }

        if ($trimmed === $this->basePath) {
            return '/';
        }

        if (str_starts_with($trimmed, $this->basePath . '/')) {
            return substr($trimmed, strlen($this->basePath));
        }

        return null;
    }

    private static function parseLimit(mixed $raw): int
    {
        if (!is_numeric($raw)) {
            return 50;
        }

        return max(1, min(500, (int) $raw));
    }

    private static function parseOptionalInt(mixed $raw): ?int
    {
        if ($raw === null || $raw === '' || !is_numeric($raw)) {
            return null;
        }

        return (int) $raw;
    }

    /**
     * @return array<array-key,mixed>
     */
    private static function queryParams(ServerRequestInterface $request): array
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

    private static function e(string $value): string
    {
        return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
    }
}
