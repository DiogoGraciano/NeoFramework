<?php
declare(strict_types=1);

namespace NeoFramework\Search\Engines;

use InvalidArgumentException;
use NeoFramework\Search\SearchEngineInterface;
use NeoFramework\Search\SearchException;
use NeoFramework\Search\SearchQuery;
use NeoFramework\Search\SearchResult;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;
use stdClass;

/**
 * Adapter HTTP REST para Elasticsearch e OpenSearch (_bulk, _delete_by_query, _search DSL).
 */
final class ElasticsearchEngine implements SearchEngineInterface
{
    private readonly string $baseUrl;
    private readonly ClientInterface $httpClient;

    public function __construct(
        string $host,
        #[SensitiveParameter] private readonly ?string $apiKey = null,
        private readonly ?string $username = null,
        #[SensitiveParameter] private readonly ?string $password = null,
        ?ClientInterface $httpClient = null,
    ) {
        $this->baseUrl = HttpSearchHelper::normalizeBaseUrl($host, 'Elasticsearch');
        $this->httpClient = $httpClient ?? HttpSearchHelper::defaultClient();
    }

    public function index(string $index, array $documents): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if ($documents === []) {
            return;
        }

        $lines = [];
        foreach ($documents as $document) {
            $lines[] = [
                'index' => [
                    '_index' => $index,
                    '_id' => $document->id,
                ],
            ];
            $lines[] = $document->attributes !== [] ? $document->attributes : new stdClass();
        }

        $this->sendBulk($lines);
    }

    public function delete(string $index, array $ids): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if ($ids === []) {
            return;
        }

        $lines = [];
        foreach ($ids as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('Document ID for deletion cannot be empty.');
            }

            $lines[] = [
                'delete' => [
                    '_index' => $index,
                    '_id' => $id,
                ],
            ];
        }

        $this->sendBulk($lines);
    }

    public function flush(string $index): void
    {
        LocalSearchHelper::assertValidIndex($index);

        HttpSearchHelper::requestJson(
            $this->httpClient,
            'POST',
            $this->baseUrl . '/' . rawurlencode($index) . '/_delete_by_query',
            $this->headers(),
            [
                'query' => [
                    'match_all' => new stdClass(),
                ],
            ],
            'Elasticsearch',
        );
    }

    public function search(string $index, SearchQuery $query): SearchResult
    {
        LocalSearchHelper::assertValidIndex($index);

        $must = $query->query !== ''
            ? [['multi_match' => ['query' => $query->query, 'fields' => ['*']]]]
            : [['match_all' => new stdClass()]];

        $bool = ['must' => $must];

        $filters = $this->buildFilters($query->filters);
        if ($filters !== []) {
            $bool['filter'] = $filters;
        }

        $dsl = [
            'from' => $query->offset(),
            'size' => $query->perPage,
            'query' => [
                'bool' => $bool,
            ],
        ];

        if ($query->sort !== []) {
            $sort = [];
            foreach ($query->sort as $field => $direction) {
                $sort[] = [$field => ['order' => $direction]];
            }
            $dsl['sort'] = $sort;
        }

        if ($query->attributes !== []) {
            $dsl['_source'] = $query->attributes;
        }

        if ($query->facets !== []) {
            $aggs = [];
            foreach ($query->facets as $field) {
                $aggs[$field] = [
                    'terms' => ['field' => $field],
                ];
            }
            $dsl['aggs'] = $aggs;
        }

        $response = HttpSearchHelper::requestJson(
            $this->httpClient,
            'POST',
            $this->baseUrl . '/' . rawurlencode($index) . '/_search',
            $this->headers(),
            $dsl,
            'Elasticsearch',
        );

        $hitsContainer = is_array($response['hits'] ?? null) ? $response['hits'] : [];
        $rawHits = is_array($hitsContainer['hits'] ?? null) ? $hitsContainer['hits'] : [];

        $hits = [];
        $includeId = $query->attributes === [] || in_array('id', $query->attributes, true);

        foreach ($rawHits as $hit) {
            if (!is_array($hit)) {
                continue;
            }

            $source = is_array($hit['_source'] ?? null) ? $hit['_source'] : [];
            if ($includeId && !array_key_exists('id', $source) && isset($hit['_id'])) {
                $source = array_merge(['id' => (string) $hit['_id']], $source);
            }

            $hits[] = $source;
        }

        $totalRaw = $hitsContainer['total'] ?? count($hits);
        $total = is_array($totalRaw) ? (int) ($totalRaw['value'] ?? 0) : (int) $totalRaw;

        $facets = [];
        if (is_array($response['aggregations'] ?? null)) {
            foreach ($response['aggregations'] as $field => $aggregation) {
                if (!is_string($field) || !is_array($aggregation) || !is_array($aggregation['buckets'] ?? null)) {
                    continue;
                }

                $counts = [];
                foreach ($aggregation['buckets'] as $bucket) {
                    if (!is_array($bucket) || !array_key_exists('key', $bucket)) {
                        continue;
                    }

                    $counts[(string) $bucket['key']] = (int) ($bucket['doc_count'] ?? 0);
                }

                $facets[$field] = $counts;
            }
        }

        $processingTimeMs = (float) ($response['took'] ?? 0.0);

        return new SearchResult(
            hits: $hits,
            total: max(0, $total),
            page: $query->page,
            perPage: $query->perPage,
            facets: $facets,
            processingTimeMs: max(0.0, $processingTimeMs),
        );
    }

    /**
     * @param list<mixed> $lines
     */
    private function sendBulk(array $lines): void
    {
        $ndjson = HttpSearchHelper::encodeNdjson($lines, 'Elasticsearch');
        $headers = array_merge($this->headers(), [
            'Content-Type' => 'application/x-ndjson',
            'Accept' => 'application/json',
        ]);

        $rawResponse = HttpSearchHelper::send(
            $this->httpClient,
            'POST',
            $this->baseUrl . '/_bulk',
            $headers,
            $ndjson,
            'Elasticsearch',
        );

        $decoded = HttpSearchHelper::decodeJson($rawResponse, 'Elasticsearch');
        if (($decoded['errors'] ?? false) === true) {
            throw new SearchException($this->extractBulkErrorMessage($decoded));
        }
    }

    /**
     * @param array<array-key, mixed> $decoded
     */
    private function extractBulkErrorMessage(array $decoded): string
    {
        if (is_array($decoded['items'] ?? null)) {
            foreach ($decoded['items'] as $item) {
                if (!is_array($item)) {
                    continue;
                }

                foreach ($item as $result) {
                    if (is_array($result) && is_array($result['error'] ?? null)) {
                        $reason = $result['error']['reason'] ?? $result['error']['type'] ?? null;
                        if (is_string($reason) && $reason !== '') {
                            return "Elasticsearch bulk operation failed: {$reason}";
                        }
                    }
                }
            }
        }

        return 'Elasticsearch bulk operation failed with errors.';
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        if ($this->apiKey !== null && $this->apiKey !== '') {
            return ['Authorization' => 'ApiKey ' . $this->apiKey];
        }

        if ($this->username !== null && $this->username !== '') {
            $token = base64_encode($this->username . ':' . ($this->password ?? ''));

            return ['Authorization' => 'Basic ' . $token];
        }

        return [];
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<array<string, mixed>>
     */
    private function buildFilters(array $filters): array
    {
        $clauses = [];

        foreach ($filters as $field => $value) {
            if (is_array($value)) {
                $clauses[] = ['terms' => [$field => array_values($value)]];
                continue;
            }

            if ($value === null) {
                $clauses[] = [
                    'bool' => [
                        'must_not' => [
                            ['exists' => ['field' => $field]],
                        ],
                    ],
                ];
                continue;
            }

            $clauses[] = ['term' => [$field => $value]];
        }

        return $clauses;
    }
}
