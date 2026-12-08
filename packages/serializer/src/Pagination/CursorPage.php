<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Pagination;

use InvalidArgumentException;
use JsonSerializable;
use NeoFramework\Serializer\Normalizer;
use NeoFramework\Serializer\SerializationContext;

/**
 * Envelope de paginação por cursor opaco (keyset / cursor pagination).
 */
final readonly class CursorPage implements JsonSerializable
{
    /** @var list<mixed> */
    public array $items;

    /**
     * @param iterable<mixed> $items
     */
    public function __construct(
        iterable $items,
        public ?string $nextCursor = null,
        public ?string $prevCursor = null,
        public int $perPage = 20,
        public ?string $basePath = null,
    ) {
        if ($perPage < 1) {
            throw new InvalidArgumentException('perPage must be at least 1.');
        }

        $this->items = array_values(is_array($items) ? $items : iterator_to_array($items, false));
    }

    public function hasMore(): bool
    {
        return $this->nextCursor !== null && $this->nextCursor !== '';
    }

    /**
     * @return array{data: list<mixed>, meta: array<string, mixed>, links: array<string, mixed>}
     */
    public function toEnvelope(Normalizer $normalizer, ?SerializationContext $context = null): array
    {
        $context ??= new SerializationContext();
        $hasMore = $this->hasMore();

        $links = [
            'prev' => null,
            'next' => null,
        ];

        if ($this->basePath !== null && $this->basePath !== '') {
            $links = [
                'prev' => $this->prevCursor !== null && $this->prevCursor !== ''
                    ? PaginationLinks::withQuery($this->basePath, ['cursor' => $this->prevCursor, 'perPage' => $this->perPage])
                    : null,
                'next' => $hasMore && $this->nextCursor !== null
                    ? PaginationLinks::withQuery($this->basePath, ['cursor' => $this->nextCursor, 'perPage' => $this->perPage])
                    : null,
            ];
        }

        return [
            'data' => PaginationLinks::normalizeItems($this->items, $normalizer, $context),
            'meta' => [
                'perPage' => $this->perPage,
                'nextCursor' => $this->nextCursor,
                'prevCursor' => $this->prevCursor,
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
