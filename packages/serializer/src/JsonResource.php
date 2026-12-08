<?php
declare(strict_types=1);

namespace NeoFramework\Serializer;

use Closure;
use JsonSerializable;
use NeoFramework\Serializer\Pagination\CursorPage;
use NeoFramework\Serializer\Pagination\OffsetPage;

/**
 * Recurso JSON tipado para transformar modelos e DTOs com controle contextual.
 *
 * @phpstan-consistent-constructor
 */
abstract class JsonResource implements JsonSerializable
{
    public function __construct(public readonly mixed $resource)
    {
    }

    /**
     * @return array<string, mixed>
     */
    abstract public function toArray(SerializationContext $context): array;

    public static function make(mixed $resource): static
    {
        return new static($resource);
    }

    /**
     * @param iterable<mixed>|OffsetPage|CursorPage $items
     */
    public static function collection(iterable|OffsetPage|CursorPage $items): ResourceCollection
    {
        return new ResourceCollection($items, static::class);
    }

    /**
     * Retorna `$value` se `$condition` for true; caso contrário retorna `$default` ou suprime a chave quando omitido.
     */
    protected function when(bool $condition, mixed $value, mixed $default = null): mixed
    {
        if ($condition) {
            return $value instanceof Closure ? $value($this->resource) : $value;
        }

        if (func_num_args() < 3) {
            return new MissingValue();
        }

        return $default instanceof Closure ? $default($this->resource) : $default;
    }

    /**
     * @return array<string, mixed>
     */
    public function jsonSerialize(): array
    {
        $normalized = (new Normalizer())->normalize($this);

        return is_array($normalized) ? $normalized : [];
    }
}
