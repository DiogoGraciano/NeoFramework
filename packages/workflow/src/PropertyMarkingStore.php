<?php
declare(strict_types=1);

namespace NeoFramework\Workflow;

use BackedEnum;
use Error;
use InvalidArgumentException;
use NeoFramework\Workflow\Exceptions\WorkflowException;
use ReflectionMethod;
use ReflectionNamedType;
use ReflectionObject;
use ReflectionProperty;
use ReflectionType;
use ReflectionUnionType;
use stdClass;

/** Lê e grava o estado do workflow via propriedade pública ou getter/setter, preservando BackedEnum. */
final class PropertyMarkingStore implements MarkingStoreInterface
{
    /**
     * @param class-string<BackedEnum>|null $enumClass
     */
    public function __construct(
        private readonly string $property = 'status',
        private readonly ?string $enumClass = null,
    ) {
        if ($property === '') {
            throw new InvalidArgumentException('Marking property name cannot be empty.');
        }

        if ($enumClass !== null && (!enum_exists($enumClass) || !is_subclass_of($enumClass, BackedEnum::class))) {
            throw new WorkflowException("Class '{$enumClass}' is not a valid BackedEnum.");
        }
    }

    public function getMarking(object $subject): string|BackedEnum
    {
        $reflection = new ReflectionObject($subject);
        $property = $this->findPublicProperty($reflection);
        if ($property !== null) {
            if (!$property->isInitialized($subject)) {
                throw new WorkflowException(sprintf(
                    'Marking property "%s::$%s" is not initialized.',
                    $subject::class,
                    $this->property,
                ));
            }

            return $this->validateMarkingValue($property->getValue($subject), $subject);
        }

        $getter = $this->findPublicGetter($reflection);
        if ($getter !== null) {
            return $this->validateMarkingValue($getter->invoke($subject), $subject);
        }

        throw new WorkflowException(sprintf(
            'Cannot read marking "%s" from subject "%s".',
            $this->property,
            $subject::class,
        ));
    }

    /**
     * @param array<string,mixed> $context
     */
    public function setMarking(object $subject, string|BackedEnum $marking, array $context = []): void
    {
        $reflection = new ReflectionObject($subject);
        $getterReturnType = $this->findPublicGetter($reflection)?->getReturnType();

        $property = $this->findPublicProperty($reflection);
        if ($property !== null) {
            $value = $this->resolveValueToWrite(
                $marking,
                $property->getType(),
                $getterReturnType,
                $subject,
                $reflection,
            );
            $property->setValue($subject, $value);

            return;
        }

        $setter = $this->findPublicSetter($reflection);
        if ($setter !== null) {
            $setterType = $setter->getParameters()[0]->getType();
            $value = $this->resolveValueToWrite(
                $marking,
                $setterType,
                $getterReturnType,
                $subject,
                $reflection,
            );
            $setter->invoke($subject, $value);

            return;
        }

        if ($subject instanceof stdClass) {
            $value = $this->resolveValueToWrite(
                $marking,
                null,
                null,
                $subject,
                $reflection,
            );
            $subject->{$this->property} = $value;

            return;
        }

        throw new WorkflowException(sprintf(
            'Cannot write marking "%s" on subject "%s".',
            $this->property,
            $subject::class,
        ));
    }

    private function findPublicProperty(ReflectionObject $reflection): ?ReflectionProperty
    {
        if (!$reflection->hasProperty($this->property)) {
            return null;
        }

        $property = $reflection->getProperty($this->property);
        if (!$property->isPublic() || $property->isStatic()) {
            return null;
        }

        return $property;
    }

    private function findPublicGetter(ReflectionObject $reflection): ?ReflectionMethod
    {
        $getterName = 'get' . ucfirst($this->property);
        if (!$reflection->hasMethod($getterName)) {
            return null;
        }

        $method = $reflection->getMethod($getterName);
        if (!$method->isPublic() || $method->isStatic() || $method->getNumberOfRequiredParameters() > 0) {
            return null;
        }

        return $method;
    }

    private function findPublicSetter(ReflectionObject $reflection): ?ReflectionMethod
    {
        $setterName = 'set' . ucfirst($this->property);
        if (!$reflection->hasMethod($setterName)) {
            return null;
        }

        $method = $reflection->getMethod($setterName);
        if (!$method->isPublic() || $method->isStatic() || $method->getNumberOfParameters() < 1) {
            return null;
        }

        return $method;
    }

    private function validateMarkingValue(mixed $value, object $subject): string|BackedEnum
    {
        if (is_string($value) || $value instanceof BackedEnum) {
            return $value;
        }

        throw new WorkflowException(sprintf(
            'Marking "%s" on "%s" must be string or BackedEnum, got %s.',
            $this->property,
            $subject::class,
            get_debug_type($value),
        ));
    }

    private function resolveValueToWrite(
        string|BackedEnum $marking,
        ?ReflectionType $targetType,
        ?ReflectionType $getterReturnType,
        object $subject,
        ReflectionObject $reflection,
    ): string|BackedEnum {
        if ($this->expectsOnlyString($targetType)) {
            return WorkflowDefinition::normalizePlace($marking);
        }

        $targetEnumClass = $this->extractEnumClass($targetType)
            ?? $this->extractEnumClass($getterReturnType)
            ?? $this->enumClass
            ?? $this->readCurrentEnumIfInitialized($subject, $reflection);

        if ($targetEnumClass !== null) {
            return WorkflowDefinition::hydrateEnum($targetEnumClass, $marking);
        }

        return $marking;
    }

    private function expectsOnlyString(?ReflectionType $type): bool
    {
        return $type instanceof ReflectionNamedType && $type->getName() === 'string';
    }

    /**
     * @return class-string<BackedEnum>|null
     */
    private function extractEnumClass(?ReflectionType $type): ?string
    {
        if ($type instanceof ReflectionNamedType) {
            if ($type->isBuiltin()) {
                return null;
            }

            $name = $type->getName();

            return enum_exists($name) && is_subclass_of($name, BackedEnum::class) ? $name : null;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                $enumClass = $this->extractEnumClass($member);
                if ($enumClass !== null) {
                    return $enumClass;
                }
            }
        }

        return null;
    }

    /**
     * @return class-string<BackedEnum>|null
     */
    private function readCurrentEnumIfInitialized(object $subject, ReflectionObject $reflection): ?string
    {
        $property = $this->findPublicProperty($reflection);
        if ($property !== null && $property->isInitialized($subject)) {
            $current = $property->getValue($subject);
            if ($current instanceof BackedEnum) {
                return $current::class;
            }
        }

        $getter = $this->findPublicGetter($reflection);
        if ($getter !== null) {
            try {
                $current = $getter->invoke($subject);
                if ($current instanceof BackedEnum) {
                    return $current::class;
                }
            } catch (Error) {
                return null;
            }
        }

        return null;
    }
}
