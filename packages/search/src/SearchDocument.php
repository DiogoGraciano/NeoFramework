<?php
declare(strict_types=1);

namespace NeoFramework\Search;

use InvalidArgumentException;

/**
 * Representação imutável de um documento pronto para indexação.
 */
final readonly class SearchDocument
{
    /**
     * @param array<string, mixed> $attributes
     */
    public function __construct(
        public string $index,
        public string $id,
        public array $attributes = [],
    ) {
        if (trim($this->index) === '') {
            throw new InvalidArgumentException('Search document index name cannot be empty.');
        }

        if (trim($this->id) === '') {
            throw new InvalidArgumentException('Search document ID cannot be empty.');
        }
    }

    public static function fromSearchable(SearchableInterface $model): self
    {
        return new self(
            index: $model->searchIndex(),
            id: $model->searchId(),
            attributes: $model->toSearchableArray(),
        );
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $index = $data['index'] ?? null;
        $id = $data['id'] ?? null;
        $attributes = $data['attributes'] ?? [];

        if (!is_string($index) || !is_string($id) || !is_array($attributes)) {
            throw new InvalidArgumentException('Invalid serialized SearchDocument payload.');
        }

        /** @var array<string, mixed> $attributes */
        return new self(
            index: $index,
            id: $id,
            attributes: $attributes,
        );
    }

    /**
     * @return array{index: string, id: string, attributes: array<string, mixed>}
     */
    public function toArray(): array
    {
        return [
            'index' => $this->index,
            'id' => $this->id,
            'attributes' => $this->attributes,
        ];
    }
}
