<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Pagination;

use InvalidArgumentException;
use JsonSerializable;
use NeoFramework\Serializer\Normalizer;
use NeoFramework\Serializer\SerializationContext;

/**
 * Envelope de paginação por offset (número da página, tamanho da página e total).
 */
final readonly class OffsetPage implements JsonSerializable
{
    /** @var list<mixed> */
    public array $items;

    /**
     * @param iterable<mixed> $items
     */
    public function __construct(
        iterable $items,
        public int $total,
        public int $page = 1,
        public int $perPage = 20,
        public ?string $basePath = null,
    ) {
        if ($total < 0) {
            throw new InvalidArgumentException('Total items cannot be negative.');
        }

        if ($page < 1) {
            throw new InvalidArgumentException('Page number must be at least 1.');
        }

        if ($perPage < 1) {
            throw new InvalidArgumentException('perPage must be at least 1.');
        }

        $this->items = array_values(is_array($items) ? $items : iterator_to_array($items, false));
    }

    public function lastPage(): int
    {
        return max(1, (int) ceil($this->total / $this->perPage));
    }

    public function hasMore(): bool
    {
        return $this->page < $this->lastPage();
    }

    /**
     * @return array{data: list<mixed>, meta: array<string, mixed>, links: array<string, mixed>}
     */
    public function toEnvelope(Normalizer $normalizer, ?SerializationContext $context = null): array
    {
        $context ??= new SerializationContext();
        $lastPage = $this->lastPage();
        $hasMore = $this->hasMore();

        $links = [
            'self' => null,
            'first' => null,
            'prev' => null,
            'next' => null,
            'last' => null,
        ];

        if ($this->basePath !== null && $this->basePath !== '') {
            $links = [
                'self' => PaginationLinks::withQuery($this->basePath, ['page' => $this->page, 'perPage' => $this->perPage]),
                'first' => PaginationLinks::withQuery($this->basePath, ['page' => 1, 'perPage' => $this->perPage]),
                'prev' => $this->page > 1
                    ? PaginationLinks::withQuery($this->basePath, ['page' => $this->page - 1, 'perPage' => $this->perPage])
                    : null,
                'next' => $hasMore
                    ? PaginationLinks::withQuery($this->basePath, ['page' => $this->page + 1, 'perPage' => $this->perPage])
                    : null,
                'last' => PaginationLinks::withQuery($this->basePath, ['page' => $lastPage, 'perPage' => $this->perPage]),
            ];
        }

        return [
            'data' => PaginationLinks::normalizeItems($this->items, $normalizer, $context),
            'meta' => [
                'total' => $this->total,
                'page' => $this->page,
                'perPage' => $this->perPage,
                'lastPage' => $lastPage,
                'hasMore' => $hasMore,
            ],
            'links' => $links,
        ];
    }

    /**
     * @return array{data: list<mixed>, meta: array<string, mixed>, links: array<string, mixed>}
     */
    public function jsonSerialize(): array
    {
        return $this->toEnvelope(new Normalizer(), new SerializationContext());
    }
}
