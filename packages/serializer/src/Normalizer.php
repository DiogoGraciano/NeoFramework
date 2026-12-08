<?php
declare(strict_types=1);

namespace NeoFramework\Serializer;

use BackedEnum;
use Closure;
use DateTimeInterface;
use JsonSerializable;
use NeoFramework\Serializer\Exceptions\SerializerException;
use NeoFramework\Serializer\Pagination\CursorPage;
use NeoFramework\Serializer\Pagination\OffsetPage;
use SplObjectStorage;
use stdClass;
use Traversable;
use UnitEnum;

/**
 * Converte objetos, DTOs, recursos, enums, datas e coleções em arrays e escalares JSON-compatíveis.
 */
final class Normalizer
{
    public function normalize(mixed $data, ?SerializationContext $context = null): mixed
    {
        /** @var SplObjectStorage<object, null> $seen */
        $seen = new SplObjectStorage();

        return $this->doNormalize($data, $context ?? new SerializationContext(), $seen);
    }

    /**
     * @param SplObjectStorage<object, null> $seen
     */
    private function doNormalize(mixed $value, SerializationContext $context, SplObjectStorage $seen): mixed
    {
        if ($value === null || is_scalar($value)) {
            return $value;
        }

        if ($value instanceof MissingValue) {
            return $value;
        }

        if ($value instanceof BackedEnum) {
            return $value->value;
        }

        if ($value instanceof UnitEnum) {
            return $value->name;
        }

        if ($value instanceof DateTimeInterface) {
            return $value->format($context->dateFormat);
        }

        if (is_resource($value) || $value instanceof Closure) {
            throw new SerializerException('Cannot normalize ' . get_debug_type($value) . '.');
        }

        if ($context->depth > $context->maxDepth) {
            return null;
        }

        if (is_array($value)) {
            return $this->normalizeArray($value, $context, $seen, incrementDepth: true);
        }

        if (!is_object($value)) {
            throw new SerializerException('Unsupported value type: ' . get_debug_type($value) . '.');
        }

        if ($seen->contains($value)) {
            if ($context->circularReferencePolicy === 'throw') {
                throw new SerializerException('Circular reference detected while normalizing ' . $value::class . '.');
            }

            return null;
        }

        $seen->attach($value);

        try {
            if ($value instanceof ResourceCollection) {
                return $this->normalizeResourceCollection($value, $context, $seen);
            }

            if ($value instanceof OffsetPage || $value instanceof CursorPage) {
                return $value->toEnvelope($this, $context);
            }

            if ($value instanceof JsonResource) {
                return $this->normalizeArray($value->toArray($context), $context, $seen, incrementDepth: true);
            }

            if ($value instanceof JsonSerializable) {
                $serialized = $value->jsonSerialize();
                if ($serialized === $value) {
                    if ($context->circularReferencePolicy === 'throw') {
                        throw new SerializerException('Circular reference detected in JsonSerializable ' . $value::class . '.');
                    }

                    return null;
                }

                if (is_array($serialized)) {
                    return $this->normalizeArray($serialized, $context, $seen, incrementDepth: true);
                }

                return $this->doNormalize($serialized, $context, $seen);
            }

            if ($value instanceof stdClass) {
                return $this->normalizeArray(get_object_vars($value), $context, $seen, incrementDepth: true);
            }

            if ($value instanceof Traversable) {
                return $this->normalizeArray(iterator_to_array($value), $context, $seen, incrementDepth: true);
            }

            return $this->normalizeObject($value, $context, $seen);
        } finally {
            $seen->detach($value);
        }
    }

    /**
     * @param array<array-key, mixed> $items
     * @param SplObjectStorage<object, null> $seen
     *
     * @return array<array-key, mixed>
     */
    private function normalizeArray(
        array $items,
        SerializationContext $context,
        SplObjectStorage $seen,
        bool $incrementDepth,
    ): array {
        $isList = array_is_list($items);
        $childContext = $incrementDepth ? $context->withDepth($context->depth + 1) : $context;
        $result = [];

        foreach ($items as $key => $item) {
            if ($item instanceof MissingValue) {
                continue;
            }

            $normalized = $this->doNormalize($item, $childContext, $seen);
            if ($normalized instanceof MissingValue) {
                continue;
            }

            if (!$isList && $context->skipNulls && $normalized === null) {
                continue;
            }

            if ($isList) {
                $result[] = $normalized;
            } else {
                $result[$key] = $normalized;
            }
        }

        return $result;
    }

    /**
     * @param SplObjectStorage<object, null> $seen
     *
     * @return array<string, mixed>
     */
    private function normalizeObject(object $object, SerializationContext $context, SplObjectStorage $seen): array
    {
        $result = [];

        foreach (PropertyMetadata::forClass($object::class) as $meta) {
            if ($meta->ignored || !$context->allowsGroups($meta->groups) || !$meta->isReadable($object)) {
                continue;
            }

            $rawValue = $meta->readValue($object);
            if ($rawValue instanceof MissingValue) {
                continue;
            }

            if ($meta->sensitive && $context->redactSensitive && $rawValue !== null) {
                $result[$meta->serializedName] = $context->sensitiveReplacement;

                continue;
            }

            $propContext = new SerializationContext(
                groups: $context->groups,
                maxDepth: $meta->maxDepth !== null
                    ? min($context->maxDepth, $context->depth + $meta->maxDepth)
                    : $context->maxDepth,
                dateFormat: $meta->dateFormat ?? $context->dateFormat,
                redactSensitive: $context->redactSensitive,
                sensitiveReplacement: $context->sensitiveReplacement,
                circularReferencePolicy: $context->circularReferencePolicy,
                skipNulls: $context->skipNulls,
                depth: $context->depth + 1,
            );

            $normalized = $this->doNormalize($rawValue, $propContext, $seen);
            if ($context->skipNulls && $normalized === null) {
                continue;
            }

            $result[$meta->serializedName] = $normalized;
        }

        return $result;
    }

    /**
     * @param SplObjectStorage<object, null> $seen
     *
     * @return array<array-key, mixed>
     */
    private function normalizeResourceCollection(
        ResourceCollection $collection,
        SerializationContext $context,
        SplObjectStorage $seen,
    ): array {
        $resource = $collection->resource;
        if ($resource instanceof OffsetPage) {
            $mapped = new OffsetPage(
                items: $collection->mapItems($resource->items),
                total: $resource->total,
                page: $resource->page,
                perPage: $resource->perPage,
                basePath: $resource->basePath,
            );

            return $mapped->toEnvelope($this, $context);
        }

        if ($resource instanceof CursorPage) {
            $mapped = new CursorPage(
                items: $collection->mapItems($resource->items),
                nextCursor: $resource->nextCursor,
                prevCursor: $resource->prevCursor,
                perPage: $resource->perPage,
                basePath: $resource->basePath,
            );

            return $mapped->toEnvelope($this, $context);
        }

        $childContext = $context->withDepth($context->depth + 1);
        $result = [];
        foreach ($collection->items() as $item) {
            $result[] = $this->doNormalize($item, $childContext, $seen);
        }

        return $result;
    }
}
