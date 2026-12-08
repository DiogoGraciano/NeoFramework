<?php
declare(strict_types=1);

namespace NeoFramework\Search;

use InvalidArgumentException;

/**
 * Query builder imutável para buscas full-text, filtros, facetas e paginação.
 */
final readonly class SearchQuery
{
    /**
     * @param array<string, mixed> $filters
     * @param array<string, 'asc'|'desc'> $sort
     * @param list<string> $facets
     * @param list<string> $attributes
     */
    public function __construct(
        public string $query = '',
        public array $filters = [],
        public array $sort = [],
        public array $facets = [],
        public array $attributes = [],
        public int $page = 1,
        public int $perPage = 20,
    ) {
        if ($this->page < 1) {
            throw new InvalidArgumentException('Search page must be at least 1.');
        }

        if ($this->perPage < 1) {
            throw new InvalidArgumentException('Search perPage must be at least 1.');
        }

        foreach ($this->sort as $field => $direction) {
            if ($field === '' || !in_array($direction, ['asc', 'desc'], true)) {
                throw new InvalidArgumentException("Invalid sort specification for field '{$field}'.");
            }
        }
    }

    public static function create(string $query = ''): self
    {
        return new self(query: $query);
    }

    public function where(string $field, mixed $value): self
    {
        if (trim($field) === '') {
            throw new InvalidArgumentException('Filter field name cannot be empty.');
        }

        $filters = $this->filters;
        $filters[$field] = $value;

        return new self(
            query: $this->query,
            filters: $filters,
            sort: $this->sort,
            facets: $this->facets,
            attributes: $this->attributes,
            page: $this->page,
            perPage: $this->perPage,
        );
    }

    /**
     * @param array<array-key, mixed> $values
     */
    public function whereIn(string $field, array $values): self
    {
        if (trim($field) === '') {
            throw new InvalidArgumentException('Filter field name cannot be empty.');
        }

        $filters = $this->filters;
        $filters[$field] = array_values($values);

        return new self(
            query: $this->query,
            filters: $filters,
            sort: $this->sort,
            facets: $this->facets,
            attributes: $this->attributes,
            page: $this->page,
            perPage: $this->perPage,
        );
    }

    public function orderBy(string $field, string $direction = 'asc'): self
    {
        if (trim($field) === '') {
            throw new InvalidArgumentException('Sort field name cannot be empty.');
        }

        $normalizedDirection = strtolower($direction);
        if ($normalizedDirection !== 'asc' && $normalizedDirection !== 'desc') {
            throw new InvalidArgumentException("Sort direction must be 'asc' or 'desc', got '{$direction}'.");
        }

        $sort = $this->sort;
        $sort[$field] = $normalizedDirection;

        return new self(
            query: $this->query,
            filters: $this->filters,
            sort: $sort,
            facets: $this->facets,
            attributes: $this->attributes,
            page: $this->page,
            perPage: $this->perPage,
        );
    }

    /**
     * @param array<array-key, string> $fields
     */
    public function facets(array $fields): self
    {
        return new self(
            query: $this->query,
            filters: $this->filters,
            sort: $this->sort,
            facets: self::normalizeFieldList($fields, 'Facet'),
            attributes: $this->attributes,
            page: $this->page,
            perPage: $this->perPage,
        );
    }

    /**
     * @param array<array-key, string> $fields
     */
    public function attributes(array $fields): self
    {
        return new self(
            query: $this->query,
            filters: $this->filters,
            sort: $this->sort,
            facets: $this->facets,
            attributes: self::normalizeFieldList($fields, 'Attribute'),
            page: $this->page,
            perPage: $this->perPage,
        );
    }

    public function paginate(int $page = 1, int $perPage = 20): self
    {
        return new self(
            query: $this->query,
            filters: $this->filters,
            sort: $this->sort,
            facets: $this->facets,
            attributes: $this->attributes,
            page: $page,
            perPage: $perPage,
        );
    }

    public function offset(): int
    {
        return ($this->page - 1) * $this->perPage;
    }

    /**
     * @param array<array-key, string> $fields
     * @return list<string>
     */
    private static function normalizeFieldList(array $fields, string $label): array
    {
        $normalized = [];
        foreach ($fields as $field) {
            if (!is_string($field) || trim($field) === '') {
                throw new InvalidArgumentException("{$label} field name must be a non-empty string.");
            }

            if (!in_array($field, $normalized, true)) {
                $normalized[] = $field;
            }
        }

        return $normalized;
    }
}
