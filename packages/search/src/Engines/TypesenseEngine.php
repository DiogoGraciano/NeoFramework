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

/**
 * Adapter HTTP REST para Typesense (NDJSON import e search API) sobre cliente PSR-18.
 */
final class TypesenseEngine implements SearchEngineInterface
{
    private readonly string $baseUrl;
    private readonly ClientInterface $httpClient;

    public function __construct(
        string $host,
        #[SensitiveParameter] private readonly string $apiKey,
        ?ClientInterface $httpClient = null,
        private readonly string $queryBy = '*',
    ) {
        $this->baseUrl = HttpSearchHelper::normalizeBaseUrl($host, 'Typesense');
        $this->httpClient = $httpClient ?? HttpSearchHelper::defaultClient();

        if ($this->apiKey === '') {
            throw new InvalidArgumentException('Typesense API key cannot be empty.');
        }

        if (trim($this->queryBy) === '') {
            throw new InvalidArgumentException('Typesense queryBy field list cannot be empty.');
        }
    }

    public function index(string $index, array $documents): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if ($documents === []) {
            return;
        }

        $lines = [];
        foreach ($documents as $document) {
            $lines[] = array_merge($document->attributes, [
                'id' => $document->id,
            ]);
        }

        $ndjson = HttpSearchHelper::encodeNdjson($lines, 'Typesense');
        $headers = array_merge($this->headers(), [
            'Content-Type' => 'text/plain',
            'Accept' => 'text/plain',
        ]);

        $responseBody = HttpSearchHelper::send(
            $this->httpClient,
            'POST',
            $this->collectionUrl($index, '/documents/import?action=upsert'),
            $headers,
            $ndjson,
            'Typesense',
        );

        $this->assertImportSucceeded($responseBody);
    }

    public function delete(string $index, array $ids): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if ($ids === []) {
            return;
        }

        $normalizedIds = [];
        foreach ($ids as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('Document ID for deletion cannot be empty.');
            }

            $normalizedIds[] = $id;
        }

        if (count($normalizedIds) === 1) {
            HttpSearchHelper::requestJson(
                $this->httpClient,
                'DELETE',
                $this->collectionUrl($index, '/documents/' . rawurlencode($normalizedIds[0])),
                $this->headers(),
                null,
                'Typesense',
            );

            return;
        }

        $formattedIds = array_map($this->formatFilterValue(...), $normalizedIds);
        $filterBy = 'id:=[' . implode(',', $formattedIds) . ']';

        HttpSearchHelper::requestJson(
            $this->httpClient,
            'DELETE',
            $this->collectionUrl($index, '/documents?filter_by=' . rawurlencode($filterBy)),
            $this->headers(),
            null,
            'Typesense',
        );
    }

    public function flush(string $index): void
    {
        LocalSearchHelper::assertValidIndex($index);

        HttpSearchHelper::requestJson(
            $this->httpClient,
            'DELETE',
            $this->collectionUrl($index, '/documents?truncate=true'),
            $this->headers(),
            null,
            'Typesense',
        );
    }

    public function search(string $index, SearchQuery $query): SearchResult
    {
        LocalSearchHelper::assertValidIndex($index);

        $params = [
            'q' => $query->query !== '' ? $query->query : '*',
            'query_by' => $this->queryBy,
            'page' => $query->page,
            'per_page' => $query->perPage,
        ];

        $filterBy = $this->buildFilterBy($query->filters);
        if ($filterBy !== '') {
            $params['filter_by'] = $filterBy;
        }

        if ($query->sort !== []) {
            $sortParts = [];
            foreach ($query->sort as $field => $direction) {
                $sortParts[] = "{$field}:{$direction}";
            }
            $params['sort_by'] = implode(',', $sortParts);
        }

        if ($query->facets !== []) {
            $params['facet_by'] = implode(',', $query->facets);
        }

        if ($query->attributes !== []) {
            $params['include_fields'] = implode(',', $query->attributes);
        }

        $url = $this->collectionUrl($index, '/documents/search?' . http_build_query($params, '', '&', PHP_QUERY_RFC3986));

        $response = HttpSearchHelper::requestJson(
            $this->httpClient,
            'GET',
            $url,
            $this->headers(),
            null,
            'Typesense',
        );

        $hits = [];
        if (is_array($response['hits'] ?? null)) {
            foreach ($response['hits'] as $hit) {
                if (!is_array($hit)) {
                    continue;
                }

                if (is_array($hit['document'] ?? null)) {
                    $hits[] = $hit['document'];
                } else {
                    $hits[] = $hit;
                }
            }
        }

        $facets = [];
        if (is_array($response['facet_counts'] ?? null)) {
            foreach ($response['facet_counts'] as $facet) {
                if (!is_array($facet) || !is_string($facet['field_name'] ?? null) || !is_array($facet['counts'] ?? null)) {
                    continue;
                }

                $fieldCounts = [];
                foreach ($facet['counts'] as $entry) {
                    if (!is_array($entry) || !isset($entry['value'])) {
                        continue;
                    }

                    $fieldCounts[(string) $entry['value']] = (int) ($entry['count'] ?? 0);
                }

                $facets[$facet['field_name']] = $fieldCounts;
            }
        }

        $requestParams = is_array($response['request_params'] ?? null) ? $response['request_params'] : [];
        $total = (int) ($response['found'] ?? count($hits));
        $page = (int) ($response['page'] ?? $query->page);
        $perPage = (int) ($requestParams['per_page'] ?? $query->perPage);
        $processingTimeMs = (float) ($response['search_time_ms'] ?? 0.0);

        return new SearchResult(
            hits: $hits,
            total: max(0, $total),
            page: max(1, $page),
            perPage: max(1, $perPage),
            facets: $facets,
            processingTimeMs: max(0.0, $processingTimeMs),
        );
    }

    private function collectionUrl(string $index, string $suffix): string
    {
        return $this->baseUrl . '/collections/' . rawurlencode($index) . $suffix;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        return ['X-TYPESENSE-API-KEY' => $this->apiKey];
    }

    private function assertImportSucceeded(string $responseBody): void
    {
        $trimmed = trim($responseBody);
        if ($trimmed === '') {
            return;
        }

        foreach (explode("\n", $trimmed) as $line) {
            $line = trim($line);
            if ($line === '') {
                continue;
            }

            $decoded = HttpSearchHelper::decodeJson($line, 'Typesense');
            if (($decoded['success'] ?? true) === false) {
                $error = is_string($decoded['error'] ?? null) ? $decoded['error'] : 'Document import error';

                throw new SearchException("Typesense bulk import failed: {$error}");
            }
        }
    }

    /**
     * @param array<string, mixed> $filters
     */
    private function buildFilterBy(array $filters): string
    {
        $clauses = [];

        foreach ($filters as $field => $value) {
            if (is_array($value)) {
                $formattedValues = array_map($this->formatFilterValue(...), array_values($value));
                $clauses[] = $field . ':=[' . implode(',', $formattedValues) . ']';
                continue;
            }

            $clauses[] = $field . ':=' . $this->formatFilterValue($value);
        }

        return implode(' && ', $clauses);
    }

    private function formatFilterValue(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if ($value === null) {
            return 'null';
        }

        $stringValue = (string) $value;
        if (strpbrk($stringValue, " \t,[]`") !== false) {
            return '`' . str_replace('`', '\\`', $stringValue) . '`';
        }

        return $stringValue;
    }
}
