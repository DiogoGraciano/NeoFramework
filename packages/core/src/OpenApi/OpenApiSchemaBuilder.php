<?php
declare(strict_types=1);

namespace NeoFramework\Core\OpenApi;

use NeoFramework\Core\Http\DtoBinder;
use NeoFramework\Core\Http\DtoMetadata;
use NeoFramework\Core\Http\DtoParameter;
use NeoFramework\Core\Validation\ValidationRule;

/**
 * Builds OpenAPI 3.1 / JSON Schema 2020-12 definitions from DTO metadata,
 * PHP types, backed enums, and NeoFramework validation attributes.
 */
final class OpenApiSchemaBuilder
{
    /** @var array<string, array<string, mixed>> */
    private array $schemas = [];

    /** @var array<class-string, string> */
    private array $classToName = [];

    /** @var array<string, class-string> */
    private array $nameToClass = [];

    private bool $problemDetailsRegistered = false;

    /** @return array<string, array<string, mixed>> */
    public function components(): array
    {
        return $this->schemas;
    }

    /** @return array<string, mixed> */
    public function problemDetailsRef(): array
    {
        if (!$this->problemDetailsRegistered) {
            $this->problemDetailsRegistered = true;
            $this->schemas['ProblemDetails'] = [
                'type' => 'object',
                'required' => ['type', 'title', 'status'],
                'properties' => [
                    'type' => ['type' => 'string', 'format' => 'uri'],
                    'title' => ['type' => 'string'],
                    'status' => ['type' => 'integer'],
                    'detail' => ['type' => 'string'],
                    'instance' => ['type' => 'string'],
                    'requestId' => ['type' => 'string'],
                    'errors' => [
                        'type' => 'object',
                        'additionalProperties' => [
                            'type' => 'array',
                            'items' => ['type' => 'string'],
                        ],
                    ],
                ],
            ];
        }

        return ['$ref' => '#/components/schemas/ProblemDetails'];
    }

    /**
     * Registers a class schema in components/schemas and returns a $ref.
     *
     * @param class-string $class
     *
     * @return array<string, mixed>
     */
    public function refForClass(string $class): array
    {
        if (isset($this->classToName[$class])) {
            return ['$ref' => '#/components/schemas/' . $this->classToName[$class]];
        }

        $name = $this->allocateSchemaName($class);
        $this->classToName[$class] = $name;
        $this->nameToClass[$name] = $class;

        // Placeholder first to break potential recursive DTO cycles.
        $this->schemas[$name] = ['type' => 'object'];

        if (is_subclass_of($class, \BackedEnum::class)) {
            $this->schemas[$name] = $this->enumSchema($class);
        } elseif (DtoBinder::supports($class)) {
            $this->schemas[$name] = $this->dtoObjectSchema(DtoMetadata::of($class));
        } else {
            $this->schemas[$name] = $this->publicPropertiesSchema($class);
        }

        return ['$ref' => '#/components/schemas/' . $name];
    }

    /**
     * Builds an inline object schema for a subset of DTO parameters (e.g. body-only fields).
     *
     * @param list<DtoParameter> $parameters
     *
     * @return array<string, mixed>
     */
    public function dtoObjectSchema(array $parameters): array
    {
        $properties = [];
        $required = [];

        foreach ($parameters as $param) {
            $key = $param->sourceKey ?? $param->name;
            $properties[$key] = $this->schemaForParameter($param);
            if (!$param->hasDefault && !$param->allowsNull) {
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

    /** @return array<string, mixed> */
    public function schemaForParameter(DtoParameter $param): array
    {
        $schema = $this->schemaForType(
            $param->type,
            $param->allowsNull,
            $param->listElementType,
        );

        if ($param->sensitive) {
            $schema['format'] = 'password';
            $schema['writeOnly'] = true;
        }

        if ($param->hasDefault && self::isJsonScalarOrNull($param->default)) {
            $schema['default'] = $param->default instanceof \BackedEnum
                ? $param->default->value
                : $param->default;
        }

        foreach ($param->rules as $rule) {
            $schema = $this->applyRule($schema, $rule);
        }

        return $schema;
    }

    /** @return array<string, mixed> */
    public function schemaForType(?string $type, bool $nullable = false, ?string $listElementType = null): array
    {
        if ($type === null || $type === 'mixed') {
            return [];
        }

        if ($type === 'array') {
            $items = $listElementType !== null
                ? $this->schemaForType($listElementType)
                : [];
            $schema = ['type' => $nullable ? ['array', 'null'] : 'array'];
            if ($items !== []) {
                $schema['items'] = $items;
            }

            return $schema;
        }

        $primitive = match ($type) {
            'int' => ['type' => 'integer'],
            'float' => ['type' => 'number'],
            'bool' => ['type' => 'boolean'],
            'string' => ['type' => 'string'],
            \DateTimeImmutable::class, \DateTime::class, \DateTimeInterface::class => [
                'type' => 'string',
                'format' => 'date-time',
            ],
            default => null,
        };

        if ($primitive !== null) {
            if ($nullable) {
                $primitive['type'] = [$primitive['type'], 'null'];
            }

            return $primitive;
        }

        if (class_exists($type) || enum_exists($type)) {
            /** @var class-string $type */
            $ref = $this->refForClass($type);
            if ($nullable) {
                return ['anyOf' => [$ref, ['type' => 'null']]];
            }

            return $ref;
        }

        return $nullable ? ['type' => ['string', 'null']] : ['type' => 'string'];
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function applyRule(array $schema, ValidationRule $rule): array
    {
        $spec = $rule->spec();
        $name = strtolower($spec->name);
        $args = $spec->arguments;

        return match ($name) {
            'email' => [...$schema, 'format' => 'email'],
            'url' => [...$schema, 'format' => 'uri'],
            'uuid' => [...$schema, 'format' => 'uuid'],
            'ip' => [...$schema, 'format' => 'ipv4'],
            'length' => $this->applyMinMax($schema, 'minLength', 'maxLength', $args[0] ?? null, $args[1] ?? null),
            'between' => $this->applyMinMax($schema, 'minimum', 'maximum', $args[0] ?? null, $args[1] ?? null),
            'min' => isset($args[0]) && (is_int($args[0]) || is_float($args[0])) ? [...$schema, 'minimum' => $args[0]] : $schema,
            'max' => isset($args[0]) && (is_int($args[0]) || is_float($args[0])) ? [...$schema, 'maximum' => $args[0]] : $schema,
            'positive' => [...$schema, 'exclusiveMinimum' => 0],
            'regex' => isset($args[0]) && is_string($args[0]) ? [...$schema, 'pattern' => self::stripRegexDelimiters($args[0])] : $schema,
            'in' => isset($args[0]) && is_array($args[0]) ? [...$schema, 'enum' => array_values($args[0])] : $schema,
            default => $schema,
        };
    }

    /**
     * @param array<string, mixed> $schema
     *
     * @return array<string, mixed>
     */
    private function applyMinMax(array $schema, string $minKey, string $maxKey, mixed $min, mixed $max): array
    {
        if (is_int($min) || is_float($min)) {
            $schema[$minKey] = $min;
        }
        if (is_int($max) || is_float($max)) {
            $schema[$maxKey] = $max;
        }

        return $schema;
    }

    /**
     * @param class-string<\BackedEnum> $enumClass
     *
     * @return array<string, mixed>
     */
    private function enumSchema(string $enumClass): array
    {
        $reflection = new \ReflectionEnum($enumClass);
        $backingType = $reflection->getBackingType();
        $type = $backingType instanceof \ReflectionNamedType && $backingType->getName() === 'int'
            ? 'integer'
            : 'string';

        return [
            'type' => $type,
            'enum' => array_map(static fn (\BackedEnum $c): int|string => $c->value, $enumClass::cases()),
        ];
    }

    /**
     * Fallback for non-DTO response classes (e.g. NeoORM Row classes or readonly value objects).
     *
     * @param class-string $class
     *
     * @return array<string, mixed>
     */
    private function publicPropertiesSchema(string $class): array
    {
        $ref = new \ReflectionClass($class);
        $properties = [];
        $required = [];

        foreach ($ref->getProperties(\ReflectionProperty::IS_PUBLIC) as $prop) {
            if ($prop->isStatic()) {
                continue;
            }
            $type = $prop->getType();
            $typeName = $type instanceof \ReflectionNamedType ? $type->getName() : null;
            $nullable = $type === null || $type->allowsNull();
            $properties[$prop->getName()] = $this->schemaForType($typeName, $nullable);
            if (!$nullable && !$prop->hasDefaultValue()) {
                $required[] = $prop->getName();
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

    /** @param class-string $class */
    private function allocateSchemaName(string $class): string
    {
        $short = ($pos = strrpos($class, '\\')) === false ? $class : substr($class, $pos + 1);
        if (!isset($this->nameToClass[$short])) {
            return $short;
        }

        return str_replace('\\', '_', ltrim($class, '\\'));
    }

    private static function stripRegexDelimiters(string $regex): string
    {
        if (strlen($regex) < 2) {
            return $regex;
        }
        $delimiter = $regex[0];
        $last = strrpos($regex, $delimiter);
        if ($last === false || $last === 0) {
            return $regex;
        }

        return substr($regex, 1, $last - 1);
    }

    private static function isJsonScalarOrNull(mixed $value): bool
    {
        return $value === null || is_scalar($value) || $value instanceof \BackedEnum;
    }
}
