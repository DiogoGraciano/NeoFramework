<?php
declare(strict_types=1);

namespace NeoFramework\Serializer;

use Countable;
use InvalidArgumentException;
use JsonSerializable;
use NeoFramework\Serializer\Pagination\CursorPage;
use NeoFramework\Serializer\Pagination\OffsetPage;

/**
 * Coleção de instâncias JsonResource com suporte transparente a OffsetPage e CursorPage.
 */
final class ResourceCollection implements Countable, JsonSerializable
{
    /** @var class-string<JsonResource>|null */
    public readonly ?string $collects;

    /**
     * @param iterable<mixed>|OffsetPage|CursorPage $resource
     * @param class-string<JsonResource>|null $collects
     */
    public function __construct(
        public readonly iterable|OffsetPage|CursorPage $resource,
        ?string $collects = null,
    ) {
        if ($collects !== null && !is_subclass_of($collects, JsonResource::class)) {
            throw new InvalidArgumentException("Class '{$collects}' must extend " . JsonResource::class . '.');
        }

        $this->collects = $collects;
    }

    /**
     * @return list<mixed>
     */
    public function items(): array
    {
        $source = match (true) {
            $this->resource instanceof OffsetPage,
            $this->resource instanceof CursorPage => $this->resource->items,
            default => $this->resource,
        };

        return $this->mapItems($source);
    }

    /**
     * @param iterable<mixed> $items
     *
     * @return list<mixed>
     */
    public function mapItems(iterable $items): array
    {
        $collects = $this->collects;
        $mapped = [];

        foreach ($items as $item) {
            if ($collects !== null && !$item instanceof JsonResource) {
                $mapped[] = $collects::make($item);
            } else {
                $mapped[] = $item;
            }
        }

        return $mapped;
    }

    public function count(): int
    {
        if ($this->resource instanceof OffsetPage || $this->resource instanceof CursorPage) {
            return count($this->resource->items);
        }

        if (is_array($this->resource)) {
            return count($this->resource);
        }

        if ($this->resource instanceof Countable) {
            return $this->resource->count();
        }

        return count($this->items());
    }

    public function jsonSerialize(): mixed
    {
        return (new Normalizer())->normalize($this);
    }
}
