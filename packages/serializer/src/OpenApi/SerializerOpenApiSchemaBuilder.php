<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\OpenApi;

use BackedEnum;
use DateTime;
use DateTimeImmutable;
use DateTimeInterface;
use NeoFramework\Serializer\Exceptions\SerializerException;
use NeoFramework\Serializer\PropertyMetadata;
use ReflectionEnum;
use ReflectionNamedType;
use ReflectionType;
use ReflectionUnionType;
use UnitEnum;

/**
 * Constrói definições OpenAPI 3.1 / JSON Schema 2020-12 para DTOs e respostas serializadas.
 */
final class SerializerOpenApiSchemaBuilder
{
    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<string, string> */
    private array $cacheKeyToName = [];

    /** @var array<string, string> */
    private array $nameToCacheKey = [];

    /**
     * @return array<string, array<string, mixed>>
     */
    public function components(): array
    {
        return $this->schemas;
    }

    /**
     * @param class-string $class
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    public function schemaForClass(string $class, array $groups = []): array
    {
        $normalizedGroups = self::normalizeGroups($groups);
        $this->refForClass($class, $normalizedGroups);
        $cacheKey = is_subclass_of($class, UnitEnum::class)
            ? $class
            : $this->cacheKey($class, $normalizedGroups);

        return $this->schemas[$this->cacheKeyToName[$cacheKey]];
    }

    /**
     * @param class-string $class
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    public function refForClass(string $class, array $groups = []): array
    {
        if (!class_exists($class) && !enum_exists($class)) {
            throw new SerializerException("Class or enum '{$class}' does not exist.");
        }

        $normalizedGroups = self::normalizeGroups($groups);
        $isEnum = is_subclass_of($class, UnitEnum::class);
        $cacheKey = $isEnum ? $class : $this->cacheKey($class, $normalizedGroups);

        if (isset($this->cacheKeyToName[$cacheKey])) {
            return ['$ref' => '#/components/schemas/' . $this->cacheKeyToName[$cacheKey]];
        }

        $name = $this->allocateSchemaName($class, $normalizedGroups, $cacheKey);
        $this->cacheKeyToName[$cacheKey] = $name;
        $this->nameToCacheKey[$name] = $cacheKey;

        // Placeholder primeiro para quebrar referências cíclicas entre classes.
        $this->schemas[$name] = ['type' => 'object'];

        if (is_subclass_of($class, BackedEnum::class)) {
            $this->schemas[$name] = $this->backedEnumSchema($class);
        } elseif (is_subclass_of($class, UnitEnum::class)) {
            $this->schemas[$name] = $this->unitEnumSchema($class);
        } else {
            $this->schemas[$name] = $this->objectSchema($class, $normalizedGroups);
        }

        return ['$ref' => '#/components/schemas/' . $name];
    }

    /**
     * @param class-string $itemClass
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    public function offsetPageSchema(string $itemClass, array $groups = []): array
    {
        return [
            'type' => 'object',
            'required' => ['data', 'meta', 'links'],
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => $this->refForClass($itemClass, $groups),
                ],
                'meta' => [
                    'type' => 'object',
                    'required' => ['total', 'page', 'perPage', 'lastPage', 'hasMore'],
                    'properties' => [
                        'total' => ['type' => 'integer'],
                        'page' => ['type' => 'integer'],
                        'perPage' => ['type' => 'integer'],
                        'lastPage' => ['type' => 'integer'],
                        'hasMore' => ['type' => 'boolean'],
                    ],
                ],
                'links' => [
                    'type' => 'object',
                    'required' => ['self', 'first', 'prev', 'next', 'last'],
                    'properties' => [
                        'self' => ['type' => ['string', 'null']],
                        'first' => ['type' => ['string', 'null']],
                        'prev' => ['type' => ['string', 'null']],
                        'next' => ['type' => ['string', 'null']],
                        'last' => ['type' => ['string', 'null']],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param class-string $itemClass
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    public function cursorPageSchema(string $itemClass, array $groups = []): array
    {
        return [
            'type' => 'object',
            'required' => ['data', 'meta', 'links'],
            'properties' => [
                'data' => [
                    'type' => 'array',
                    'items' => $this->refForClass($itemClass, $groups),
                ],
                'meta' => [
                    'type' => 'object',
                    'required' => ['perPage', 'nextCursor', 'prevCursor', 'hasMore'],
                    'properties' => [
                        'perPage' => ['type' => 'integer'],
                        'nextCursor' => ['type' => ['string', 'null']],
                        'prevCursor' => ['type' => ['string', 'null']],
                        'hasMore' => ['type' => 'boolean'],
                    ],
                ],
                'links' => [
                    'type' => 'object',
                    'required' => ['prev', 'next'],
                    'properties' => [
                        'prev' => ['type' => ['string', 'null']],
                        'next' => ['type' => ['string', 'null']],
                    ],
                ],
            ],
        ];
    }

    /**
     * @param class-string $class
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    private function objectSchema(string $class, array $groups): array
    {
        $properties = [];
        $required = [];

        foreach (PropertyMetadata::forClass($class) as $meta) {
            if ($meta->ignored) {
                continue;
            }

            if ($groups !== [] && array_intersect($groups, $meta->groups) === []) {
                continue;
            }

            $key = $meta->serializedName;
            $properties[$key] = $this->schemaForMember($meta, $groups);

            $allowsNull = $meta->type === null || $meta->type->allowsNull();
            if (!$allowsNull && !$meta->hasDefault) {
                $required[] = $key;
            }
        }

        $schema = [
            'type' => 'object',
            'properties' => $properties,
        ];

        if ($required !== []) {
            $schema['required'] = $required;
        }

        return $schema;
    }

    /**
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    private function schemaForMember(PropertyMetadata $meta, array $groups): array
    {
        $schema = $this->schemaForReflectionType(
            $meta->type,
            $meta->listElementType,
            $meta->dateFormat,
            $groups,
        );

        if ($meta->sensitive) {
            $schema['format'] = 'password';
        }

        return $schema;
    }

    /**
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    private function schemaForReflectionType(
        ?ReflectionType $type,
        ?string $listElementType,
        ?string $dateFormat,
        array $groups,
    ): array {
        if ($type === null) {
            return [];
        }

        if ($type instanceof ReflectionNamedType) {
            return $this->schemaForNamedType(
                $type->getName(),
                $type->allowsNull(),
                $listElementType,
                $dateFormat,
                $groups,
            );
        }

        if ($type instanceof ReflectionUnionType) {
            $variants = [];
            $hasNull = false;

            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && $member->getName() === 'null') {
                    $hasNull = true;

                    continue;
                }

                $variants[] = $this->schemaForReflectionType($member, $listElementType, $dateFormat, $groups);
            }

            if ($hasNull) {
                $variants[] = ['type' => 'null'];
            }

            return $variants === [] ? [] : ['anyOf' => $variants];
        }

        return [];
    }

    /**
     * @param list<string> $groups
     *
     * @return array<string, mixed>
     */
    private function schemaForNamedType(
        string $typeName,
        bool $nullable,
        ?string $listElementType,
        ?string $dateFormat,
        array $groups,
    ): array {
        if ($typeName === 'mixed' || $typeName === 'object') {
            return [];
        }

        if ($typeName === 'null') {
            return ['type' => 'null'];
        }

        if ($typeName === 'array') {
            $items = $listElementType !== null
                ? $this->schemaForNamedType($listElementType, false, null, $dateFormat, $groups)
                : [];
            $schema = ['type' => $nullable ? ['array', 'null'] : 'array'];
            if ($items !== []) {
                $schema['items'] = $items;
            }

            return $schema;
        }

        if (in_array($typeName, [DateTimeImmutable::class, DateTime::class, DateTimeInterface::class], true)) {
            $schema = ['type' => $nullable ? ['string', 'null'] : 'string'];
            $format = self::openApiDateFormat($dateFormat);
            if ($format !== null) {
                $schema['format'] = $format;
            }

            return $schema;
        }

        $primitive = match ($typeName) {
            'int' => 'integer',
            'float' => 'number',
            'bool' => 'boolean',
            'string' => 'string',
            default => null,
        };

        if ($primitive !== null) {
            return ['type' => $nullable ? [$primitive, 'null'] : $primitive];
        }

        if (class_exists($typeName) || enum_exists($typeName)) {
            $ref = $this->refForClass($typeName, $groups);
            if ($nullable) {
                return ['anyOf' => [$ref, ['type' => 'null']]];
            }

            return $ref;
        }

        return ['type' => $nullable ? ['string', 'null'] : 'string'];
    }

    /**
     * @param class-string<BackedEnum> $enumClass
     *
     * @return array<string, mixed>
     */
    private function backedEnumSchema(string $enumClass): array
    {
        $reflection = new ReflectionEnum($enumClass);
        $backingType = $reflection->getBackingType();
        $type = $backingType instanceof ReflectionNamedType && $backingType->getName() === 'int'
            ? 'integer'
            : 'string';

        return [
            'type' => $type,
            'enum' => array_map(static fn (BackedEnum $case): int|string => $case->value, $enumClass::cases()),
        ];
    }

    /**
     * @param class-string<UnitEnum> $enumClass
     *
     * @return array<string, mixed>
     */
    private function unitEnumSchema(string $enumClass): array
    {
        return [
            'type' => 'string',
            'enum' => array_map(static fn (UnitEnum $case): string => $case->name, $enumClass::cases()),
        ];
    }

    /**
     * @param class-string $class
     * @param list<string> $groups
     */
    private function allocateSchemaName(string $class, array $groups, string $cacheKey): string
    {
        $short = ($pos = strrpos($class, '\\')) === false ? $class : substr($class, $pos + 1);
        if (!isset($this->nameToCacheKey[$short]) || $this->nameToCacheKey[$short] === $cacheKey) {
            return $short;
        }

        if ($groups !== []) {
            $grouped = $short . '_' . implode('_', $groups);
            if (!isset($this->nameToCacheKey[$grouped]) || $this->nameToCacheKey[$grouped] === $cacheKey) {
                return $grouped;
            }
        }

        $fqcn = str_replace('\\', '_', ltrim($class, '\\'));

        return $groups === [] ? $fqcn : $fqcn . '_' . implode('_', $groups);
    }

    /**
     * @param class-string $class
     * @param list<string> $groups
     */
    private function cacheKey(string $class, array $groups): string
    {
        return $class . '|' . implode(',', $groups);
    }

    /**
     * @param list<string> $groups
     *
     * @return list<string>
     */
    private static function normalizeGroups(array $groups): array
    {
        $clean = array_values(array_unique(array_filter(
            $groups,
            static fn (string $group): bool => $group !== '',
        )));
        sort($clean);

        return $clean;
    }

    private static function openApiDateFormat(?string $dateFormat): ?string
    {
        return match ($dateFormat) {
            null,
            DateTimeInterface::ATOM,
            DateTimeInterface::RFC3339,
            DateTimeInterface::RFC3339_EXTENDED,
            DateTimeInterface::ISO8601,
            DateTimeInterface::ISO8601_EXPANDED,
            DateTimeInterface::W3C,
            'Y-m-d\TH:i:sP',
            'c' => 'date-time',
            'Y-m-d' => 'date',
            'H:i:s' => 'time',
            default => null,
        };
    }
}
