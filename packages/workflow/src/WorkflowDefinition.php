<?php
declare(strict_types=1);

namespace NeoFramework\Workflow;

use BackedEnum;
use Closure;
use InvalidArgumentException;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Workflow\Attributes\Transition;
use NeoFramework\Workflow\Exceptions\WorkflowException;
use ReflectionAttribute;
use ReflectionClass;
use ReflectionMethod;
use ValueError;

/** Definição imutável de um workflow (estados, estado inicial e transições). */
final readonly class WorkflowDefinition
{
    /** @var list<string> */
    public array $places;

    /** @var array<string,TransitionDefinition> */
    public array $transitions;

    /**
     * @param list<string> $places
     * @param array<string,TransitionDefinition> $transitions
     * @param class-string<BackedEnum>|null $enumClass
     */
    public function __construct(
        public string $name,
        array $places,
        public string $initialPlace,
        array $transitions = [],
        public ?string $enumClass = null,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Workflow name cannot be empty.');
        }

        if ($initialPlace === '') {
            throw new InvalidArgumentException("Workflow '{$name}' initial place cannot be empty.");
        }

        if ($enumClass !== null && (!enum_exists($enumClass) || !is_subclass_of($enumClass, BackedEnum::class))) {
            throw new WorkflowException("Class '{$enumClass}' is not a valid BackedEnum.");
        }

        $normalizedPlaces = array_values(array_unique($places));
        if ($normalizedPlaces === []) {
            throw new WorkflowException("Workflow '{$name}' must define at least one place.");
        }

        foreach ($normalizedPlaces as $place) {
            if ($place === '') {
                throw new InvalidArgumentException("Workflow '{$name}' cannot contain an empty place.");
            }
        }

        if (!in_array($initialPlace, $normalizedPlaces, true)) {
            throw new WorkflowException("Initial place '{$initialPlace}' is not defined in workflow '{$name}'.");
        }

        $indexedTransitions = [];
        foreach ($transitions as $key => $transition) {
            if ($key !== $transition->name) {
                throw new WorkflowException("Transition key '{$key}' does not match transition name '{$transition->name}'.");
            }

            foreach ($transition->from as $fromPlace) {
                if (!in_array($fromPlace, $normalizedPlaces, true)) {
                    throw new WorkflowException("Transition '{$transition->name}' references unknown source place '{$fromPlace}'.");
                }
            }

            if (!in_array($transition->to, $normalizedPlaces, true)) {
                throw new WorkflowException("Transition '{$transition->name}' references unknown target place '{$transition->to}'.");
            }

            $indexedTransitions[$transition->name] = $transition;
        }

        $this->places = $normalizedPlaces;
        $this->transitions = $indexedTransitions;
    }

    /**
     * @param class-string $class
     */
    public static function fromAttributeClass(
        string $class,
        string $name,
        string|BackedEnum $initialPlace,
        ?object $attributeTargetInstance = null,
    ): self {
        if (!class_exists($class)) {
            throw new WorkflowException("Workflow attribute class '{$class}' does not exist.");
        }

        $reflection = new ReflectionClass($class);
        $attributes = $reflection->getAttributes(Transition::class, ReflectionAttribute::IS_INSTANCEOF);
        if ($attributes === []) {
            throw new WorkflowException("No #[Transition] attributes found on class '{$class}'.");
        }

        $enumClass = null;
        $initial = self::extractPlaceAndEnum($initialPlace, $enumClass);
        $places = [$initial];
        $transitions = [];

        foreach ($attributes as $attribute) {
            /** @var Transition $attr */
            $attr = $attribute->newInstance();
            if (isset($transitions[$attr->name])) {
                throw new WorkflowException("Duplicate transition '{$attr->name}' in workflow '{$name}'.");
            }

            $fromPlaces = [];
            foreach ($attr->from as $fromItem) {
                $normalizedFrom = self::extractPlaceAndEnum($fromItem, $enumClass);
                $fromPlaces[] = $normalizedFrom;
                if (!in_array($normalizedFrom, $places, true)) {
                    $places[] = $normalizedFrom;
                }
            }

            $toPlace = self::extractPlaceAndEnum($attr->to, $enumClass);
            if (!in_array($toPlace, $places, true)) {
                $places[] = $toPlace;
            }

            $guard = self::resolveAttributeGuard($reflection, $class, $attr->guardMethod, $attributeTargetInstance);

            $transitions[$attr->name] = new TransitionDefinition(
                name: $attr->name,
                from: $fromPlaces,
                to: $toPlace,
                ability: $attr->ability,
                guard: $guard,
            );
        }

        return new self(
            name: $name,
            places: $places,
            initialPlace: $initial,
            transitions: $transitions,
            enumClass: $enumClass,
        );
    }

    public function transition(string $name): ?TransitionDefinition
    {
        return $this->transitions[$name] ?? null;
    }

    public function hasTransition(string $name): bool
    {
        return isset($this->transitions[$name]);
    }

    public function hasPlace(string $place): bool
    {
        return in_array($place, $this->places, true);
    }

    public static function normalizePlace(string|BackedEnum $place): string
    {
        return $place instanceof BackedEnum ? (string) $place->value : $place;
    }

    /**
     * @param class-string<BackedEnum>|null $enumClass
     */
    public static function extractPlaceAndEnum(string|BackedEnum $place, ?string &$enumClass): string
    {
        if ($place instanceof BackedEnum) {
            if ($enumClass === null) {
                $enumClass = $place::class;
            } elseif ($enumClass !== $place::class) {
                throw new WorkflowException(sprintf(
                    'Cannot mix BackedEnum types "%s" and "%s" in the same workflow.',
                    $enumClass,
                    $place::class,
                ));
            }

            return (string) $place->value;
        }

        if ($place === '') {
            throw new InvalidArgumentException('Workflow place name cannot be empty.');
        }

        return $place;
    }

    /**
     * @param class-string<BackedEnum> $enumClass
     */
    public static function hydrateEnum(string $enumClass, string|BackedEnum $marking): BackedEnum
    {
        if ($marking instanceof $enumClass) {
            return $marking;
        }

        if ($marking instanceof BackedEnum) {
            throw new WorkflowException(sprintf(
                'Expected enum "%s", got "%s".',
                $enumClass,
                $marking::class,
            ));
        }

        $cases = $enumClass::cases();
        if ($cases !== [] && is_int($cases[0]->value)) {
            if (filter_var($marking, FILTER_VALIDATE_INT) === false) {
                throw new WorkflowException("Invalid value '{$marking}' for integer-backed enum '{$enumClass}'.");
            }

            try {
                return $enumClass::from((int) $marking);
            } catch (ValueError $e) {
                throw new WorkflowException("Invalid value '{$marking}' for enum '{$enumClass}'.", 0, $e);
            }
        }

        try {
            return $enumClass::from($marking);
        } catch (ValueError $e) {
            throw new WorkflowException("Invalid value '{$marking}' for enum '{$enumClass}'.", 0, $e);
        }
    }

    /**
     * @param ReflectionClass<object> $reflection
     * @param class-string $class
     */
    private static function resolveAttributeGuard(
        ReflectionClass $reflection,
        string $class,
        ?string $guardMethod,
        ?object $attributeTargetInstance,
    ): ?Closure {
        if ($guardMethod === null) {
            return null;
        }

        if ($attributeTargetInstance !== null) {
            if (!method_exists($attributeTargetInstance, $guardMethod)) {
                throw new WorkflowException(sprintf(
                    'Guard method "%s::%s()" does not exist.',
                    $attributeTargetInstance::class,
                    $guardMethod,
                ));
            }

            $method = new ReflectionMethod($attributeTargetInstance, $guardMethod);
            if (!$method->isPublic()) {
                throw new WorkflowException(sprintf(
                    'Guard method "%s::%s()" must be public.',
                    $attributeTargetInstance::class,
                    $guardMethod,
                ));
            }

            return $method->getClosure($attributeTargetInstance);
        }

        if (!$reflection->hasMethod($guardMethod)) {
            throw new WorkflowException("Guard method '{$class}::{$guardMethod}()' does not exist.");
        }

        $method = $reflection->getMethod($guardMethod);
        if (!$method->isPublic()) {
            throw new WorkflowException("Guard method '{$class}::{$guardMethod}()' must be public.");
        }

        if ($method->isStatic()) {
            return $method->getClosure(null);
        }

        return static function (object $subject, ?IdentityInterface $identity = null, array $context = []) use ($class, $guardMethod): bool {
            if (!$subject instanceof $class) {
                throw new WorkflowException(sprintf(
                    'Guard method "%s::%s()" requires an attribute target instance or a subject of type "%s".',
                    $class,
                    $guardMethod,
                    $class,
                ));
            }

            $subjectMethod = new ReflectionMethod($subject, $guardMethod);

            return TransitionDefinition::invokeGuard(
                $subjectMethod->getClosure($subject),
                $subject,
                $identity,
                $context,
            );
        };
    }
}
