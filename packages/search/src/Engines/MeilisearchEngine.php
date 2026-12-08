<?php
declare(strict_types=1);

namespace NeoFramework\Search\Engines;

use InvalidArgumentException;
use NeoFramework\Search\SearchEngineInterface;
use NeoFramework\Search\SearchQuery;
use NeoFramework\Search\SearchResult;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * Adapter HTTP REST para Meilisearch sobre cliente PSR-18.
 */
final class MeilisearchEngine implements SearchEngineInterface
{
    private readonly string $baseUrl;
    private readonly ClientInterface $httpClient;

    public function __construct(
        string $host,
        #[SensitiveParameter] private readonly ?string $apiKey = null,
        ?ClientInterface $httpClient = null,
        private readonly string $primaryKey = 'id',
    ) {
        $this->baseUrl = HttpSearchHelper::normalizeBaseUrl($host, 'Meilisearch');
        $this->httpClient = $httpClient ?? HttpSearchHelper::defaultClient();

        if (trim($this->primaryKey) === '') {
            throw new InvalidArgumentException('Meilisearch primaryKey cannot be empty.');
        }
    }

    public function index(string $index, array $documents): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if ($documents === []) {
            return;
        }

        $payload = [];
        foreach ($documents as $document) {
            $payload[] = array_merge($document->attributes, [
                $this->primaryKey => $document->id,
            ]);
        }

        HttpSearchHelper::requestJson(
            $this->httpClient,
            'POST',
            $this->indexUrl($index, '/documents'),
            $this->headers(),
            $payload,
            'Meilisearch',
        );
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

        HttpSearchHelper::requestJson(
            $this->httpClient,
            'POST',
            $this->indexUrl($index, '/documents/delete-batch'),
            $this->headers(),
            $normalizedIds,
            'Meilisearch',
        );
    }

    public function flush(string $index): void
    {
        LocalSearchHelper::assertValidIndex($index);

        HttpSearchHelper::requestJson(
            $this->httpClient,
            'DELETE',
            $this->indexUrl($index, '/documents'),
            $this->headers(),
            null,
            'Meilisearch',
        );
    }

    public function search(string $index, SearchQuery $query): SearchResult
    {
        LocalSearchHelper::assertValidIndex($index);

        $body = [
            'q' => $query->query,
            'page' => $query->page,
            'hitsPerPage' => $query->perPage,
        ];

        $filters = $this->buildFilters($query->filters);
        if ($filters !== []) {
            $body['filter'] = $filters;
        }

        if ($query->sort !== []) {
            $sort = [];
            foreach ($query->sort as $field => $direction) {
                $sort[] = "{$field}:{$direction}";
            }
            $body['sort'] = $sort;
        }

        if ($query->facets !== []) {
            $body['facets'] = $query->facets;
        }

        if ($query->attributes !== []) {
            $body['attributesToRetrieve'] = $query->attributes;
        }

        $response = HttpSearchHelper::requestJson(
            $this->httpClient,
            'POST',
            $this->indexUrl($index, '/search'),
            $this->headers(),
            $body,
            'Meilisearch',
        );

        /** @var list<array<string, mixed>> $hits */
        $hits = array_values(array_filter(
            is_array($response['hits'] ?? null) ? $response['hits'] : [],
            'is_array',
        ));

        $facets = [];
        if (is_array($response['facetDistribution'] ?? null)) {
            foreach ($response['facetDistribution'] as $field => $counts) {
                if (!is_string($field) || !is_array($counts)) {
                    continue;
                }

                $normalizedCounts = [];
                foreach ($counts as $value => $count) {
                    $normalizedCounts[(string) $value] = (int) $count;
                }
                $facets[$field] = $normalizedCounts;
            }
        }

        $total = (int) ($response['totalHits'] ?? $response['estimatedTotalHits'] ?? count($hits));
        $page = (int) ($response['page'] ?? $query->page);
        $perPage = (int) ($response['hitsPerPage'] ?? $response['limit'] ?? $query->perPage);
        $processingTimeMs = (float) ($response['processingTimeMs'] ?? 0.0);

        return new SearchResult(
            hits: $hits,
            total: max(0, $total),
            page: max(1, $page),
            perPage: max(1, $perPage),
            facets: $facets,
            processingTimeMs: max(0.0, $processingTimeMs),
        );
    }

    private function indexUrl(string $index, string $suffix): string
    {
        return $this->baseUrl . '/indexes/' . rawurlencode($index) . $suffix;
    }

    /**
     * @return array<string, string>
     */
    private function headers(): array
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            return [];
        }

        return ['Authorization' => 'Bearer ' . $this->apiKey];
    }

    /**
     * @param array<string, mixed> $filters
     * @return list<string>
     */
    private function buildFilters(array $filters): array
    {
        $clauses = [];

        foreach ($filters as $field => $value) {
            if (is_array($value)) {
                $formattedValues = array_map($this->formatFilterValue(...), array_values($value));
                $clauses[] = $field . ' IN [' . implode(', ', $formattedValues) . ']';
                continue;
            }

            if ($value === null) {
                $clauses[] = "{$field} IS NULL";
                continue;
            }

            $clauses[] = $field . ' = ' . $this->formatFilterValue($value);
        }

        return $clauses;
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
        $escaped = str_replace(['\\', '"'], ['\\\\', '\\"'], $stringValue);

        return '"' . $escaped . '"';
    }
}
