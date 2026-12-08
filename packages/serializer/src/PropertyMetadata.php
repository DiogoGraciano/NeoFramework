<?php
declare(strict_types=1);

namespace NeoFramework\Serializer;

use NeoFramework\Core\Attributes\ListOf;
use NeoFramework\Core\Attributes\Sensitive;
use NeoFramework\Serializer\Attributes\DateFormat;
use NeoFramework\Serializer\Attributes\Groups;
use NeoFramework\Serializer\Attributes\Ignore;
use NeoFramework\Serializer\Attributes\MaxDepth;
use NeoFramework\Serializer\Attributes\SerializedName;
use NeoFramework\Serializer\Exceptions\SerializerException;
use PropertyHookType;
use ReflectionClass;
use ReflectionMethod;
use ReflectionParameter;
use ReflectionProperty;
use ReflectionType;

/**
 * Cache interno de metadados de propriedades públicas e getters anotados.
 *
 * @internal
 */
final class PropertyMetadata
{
    /** @var array<class-string, list<self>> */
    private static array $cache = [];

    /**
     * @param list<string> $groups
     */
    private function __construct(
        public readonly string $name,
        public readonly string $serializedName,
        public readonly array $groups,
        public readonly bool $ignored,
        public readonly bool $sensitive,
        public readonly ?int $maxDepth,
        public readonly ?string $dateFormat,
        public readonly ?string $listElementType,
        public readonly ?ReflectionType $type,
        public readonly bool $hasDefault,
        private readonly ?ReflectionProperty $property,
        private readonly ?ReflectionMethod $method,
    ) {
    }

    /**
     * @param class-string $class
     *
     * @return list<self>
     */
    public static function forClass(string $class): array
    {
        return self::$cache[$class] ??= self::inspectClass($class);
    }

    public static function reset(): void
    {
        self::$cache = [];
    }

    public function isReadable(object $object): bool
    {
        if ($this->property !== null) {
            if ($this->property->isVirtual() && !$this->property->hasHook(PropertyHookType::Get)) {
                return false;
            }

            return $this->property->isInitialized($object);
        }

        return $this->method !== null;
    }

    public function readValue(object $object): mixed
    {
        if ($this->property !== null) {
            return $this->property->getValue($object);
        }

        if ($this->method !== null) {
            return $this->method->invoke($object);
        }

        throw new SerializerException("Member '{$this->name}' has no readable backing reflection.");
    }

    /**
     * @param class-string $class
     *
     * @return list<self>
     */
    private static function inspectClass(string $class): array
    {
        $reflection = new ReflectionClass($class);
        $constructorParams = self::constructorParameters($reflection->getConstructor());
        $members = [];

        foreach ($reflection->getProperties(ReflectionProperty::IS_PUBLIC) as $property) {
            if ($property->isStatic()) {
                continue;
            }

            $ctorParam = $constructorParams[$property->getName()] ?? null;
            $declaringParam = self::declaringParameter($property);
            $serializedNameAttr = self::firstAttribute(SerializedName::class, $ctorParam, $declaringParam, $property);
            $maxDepthAttr = self::firstAttribute(MaxDepth::class, $ctorParam, $declaringParam, $property);
            $dateFormatAttr = self::firstAttribute(DateFormat::class, $ctorParam, $declaringParam, $property);
            $listOfAttr = self::firstAttribute(ListOf::class, $ctorParam, $declaringParam, $property);

            $members[] = new self(
                name: $property->getName(),
                serializedName: $serializedNameAttr instanceof SerializedName ? $serializedNameAttr->name : $property->getName(),
                groups: self::collectGroups($property, $ctorParam, $declaringParam),
                ignored: self::hasAttribute(Ignore::class, $property, $ctorParam, $declaringParam),
                sensitive: self::hasAttribute(Sensitive::class, $property, $ctorParam, $declaringParam),
                maxDepth: $maxDepthAttr instanceof MaxDepth ? $maxDepthAttr->depth : null,
                dateFormat: $dateFormatAttr instanceof DateFormat ? $dateFormatAttr->format : null,
                listElementType: $listOfAttr instanceof ListOf ? $listOfAttr->type : null,
                type: $property->getType(),
                hasDefault: $property->hasDefaultValue()
                    || ($ctorParam !== null && $ctorParam->isDefaultValueAvailable())
                    || ($declaringParam !== null && $declaringParam->isDefaultValueAvailable()),
                property: $property,
                method: null,
            );
        }

        foreach ($reflection->getMethods(ReflectionMethod::IS_PUBLIC) as $method) {
            if (!self::isSerializableGetter($method)) {
                continue;
            }

            $serializedNameAttr = self::firstAttribute(SerializedName::class, $method);
            $maxDepthAttr = self::firstAttribute(MaxDepth::class, $method);
            $dateFormatAttr = self::firstAttribute(DateFormat::class, $method);
            $listOfAttr = self::firstAttribute(ListOf::class, $method);

            $members[] = new self(
                name: $method->getName(),
                serializedName: $serializedNameAttr instanceof SerializedName
                    ? $serializedNameAttr->name
                    : self::defaultMethodSerializedName($method->getName()),
                groups: self::collectGroups($method),
                ignored: self::hasAttribute(Ignore::class, $method),
                sensitive: self::hasAttribute(Sensitive::class, $method),
                maxDepth: $maxDepthAttr instanceof MaxDepth ? $maxDepthAttr->depth : null,
                dateFormat: $dateFormatAttr instanceof DateFormat ? $dateFormatAttr->format : null,
                listElementType: $listOfAttr instanceof ListOf ? $listOfAttr->type : null,
                type: $method->getReturnType(),
                hasDefault: false,
                property: null,
                method: $method,
            );
        }

        return $members;
    }

    /**
     * @return array<string, ReflectionParameter>
     */
    private static function constructorParameters(?ReflectionMethod $constructor): array
    {
        if ($constructor === null) {
            return [];
        }

        $map = [];
        foreach ($constructor->getParameters() as $parameter) {
            $map[$parameter->getName()] = $parameter;
        }

        return $map;
    }

    private static function declaringParameter(ReflectionProperty $property): ?ReflectionParameter
    {
        $constructor = $property->getDeclaringClass()->getConstructor();
        if ($constructor === null) {
            return null;
        }

        foreach ($constructor->getParameters() as $parameter) {
            if ($parameter->getName() === $property->getName()) {
                return $parameter;
            }
        }

        return null;
    }

    private static function isSerializableGetter(ReflectionMethod $method): bool
    {
        if (
            $method->isStatic()
            || $method->isAbstract()
            || $method->isConstructor()
            || $method->isDestructor()
            || str_starts_with($method->getName(), '__')
            || $method->getNumberOfRequiredParameters() > 0
        ) {
            return false;
        }

        return $method->getAttributes(Groups::class) !== []
            || $method->getAttributes(SerializedName::class) !== [];
    }

    private static function defaultMethodSerializedName(string $methodName): string
    {
        if (preg_match('/^get([A-Z].*)$/', $methodName, $matches) === 1) {
            return lcfirst($matches[1]);
        }

        return $methodName;
    }

    /**
     * @return list<string>
     */
    private static function collectGroups(ReflectionProperty|ReflectionMethod|ReflectionParameter|null ...$targets): array
    {
        $groups = [];
        foreach ($targets as $target) {
            if ($target === null) {
                continue;
            }

            foreach ($target->getAttributes(Groups::class) as $attribute) {
                $instance = $attribute->newInstance();
                foreach ($instance->groups as $group) {
                    $groups[] = $group;
                }
            }
        }

        return array_values(array_unique($groups));
    }

    /**
     * @template T of object
     *
     * @param class-string<T> $attributeClass
     *
     * @return T|null
     */
    private static function firstAttribute(
        string $attributeClass,
        ReflectionProperty|ReflectionMethod|ReflectionParameter|null ...$targets,
    ): ?object {
        foreach ($targets as $target) {
            if ($target === null) {
                continue;
            }

            $attributes = $target->getAttributes($attributeClass);
            if ($attributes !== []) {
                return $attributes[0]->newInstance();
            }
        }

        return null;
    }

    /**
     * @param class-string $attributeClass
     */
    private static function hasAttribute(
        string $attributeClass,
        ReflectionProperty|ReflectionMethod|ReflectionParameter|null ...$targets,
    ): bool {
        foreach ($targets as $target) {
            if ($target !== null && $target->getAttributes($attributeClass) !== []) {
                return true;
            }
        }

        return false;
    }
}
