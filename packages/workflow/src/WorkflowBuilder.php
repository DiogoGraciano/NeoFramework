<?php
declare(strict_types=1);

namespace NeoFramework\Workflow;

use BackedEnum;
use InvalidArgumentException;
use NeoFramework\Workflow\Exceptions\WorkflowException;

/** Builder fluente para construção de WorkflowDefinition com strings ou BackedEnum. */
final class WorkflowBuilder
{
    private ?string $initialPlace = null;

    /** @var list<string> */
    private array $explicitPlaces = [];

    /** @var array<string,TransitionDefinition> */
    private array $transitions = [];

    /** @var class-string<BackedEnum>|null */
    private ?string $enumClass = null;

    public function __construct(private readonly string $name)
    {
        if ($name === '') {
            throw new InvalidArgumentException('Workflow name cannot be empty.');
        }
    }

    public static function create(string $name): self
    {
        return new self($name);
    }

    public function initial(string|BackedEnum $place): self
    {
        $this->initialPlace = WorkflowDefinition::extractPlaceAndEnum($place, $this->enumClass);

        return $this;
    }

    /**
     * @param string|BackedEnum|array<array-key,string|BackedEnum> ...$places
     */
    public function places(string|BackedEnum|array ...$places): self
    {
        foreach ($places as $item) {
            if (is_array($item)) {
                foreach ($item as $place) {
                    $this->appendExplicitPlace($place);
                }

                continue;
            }

            if (is_string($item) && enum_exists($item) && is_subclass_of($item, BackedEnum::class)) {
                foreach ($item::cases() as $case) {
                    $this->appendExplicitPlace($case);
                }

                continue;
            }

            $this->appendExplicitPlace($item);
        }

        return $this;
    }

    /**
     * @param class-string<BackedEnum> $enumClass
     */
    public function enum(string $enumClass): self
    {
        if (!enum_exists($enumClass) || !is_subclass_of($enumClass, BackedEnum::class)) {
            throw new WorkflowException("Class '{$enumClass}' is not a valid BackedEnum.");
        }

        if ($this->enumClass !== null && $this->enumClass !== $enumClass) {
            throw new WorkflowException(sprintf(
                'Cannot mix BackedEnum types "%s" and "%s" in the same workflow.',
                $this->enumClass,
                $enumClass,
            ));
        }

        $this->enumClass = $enumClass;

        return $this;
    }

    /**
     * @param string|BackedEnum|array<array-key,string|BackedEnum> $from
     */
    public function transition(
        string $name,
        string|BackedEnum|array $from,
        string|BackedEnum $to,
        ?callable $guard = null,
        ?string $ability = null,
    ): self {
        if (isset($this->transitions[$name])) {
            throw new WorkflowException("Duplicate transition '{$name}' in workflow '{$this->name}'.");
        }

        $fromItems = is_array($from) ? $from : [$from];
        $fromPlaces = [];
        foreach ($fromItems as $item) {
            $fromPlaces[] = WorkflowDefinition::extractPlaceAndEnum($item, $this->enumClass);
        }

        $toPlace = WorkflowDefinition::extractPlaceAndEnum($to, $this->enumClass);

        $this->transitions[$name] = new TransitionDefinition(
            name: $name,
            from: $fromPlaces,
            to: $toPlace,
            ability: $ability,
            guard: $guard,
        );

        return $this;
    }

    public function build(): WorkflowDefinition
    {
        if ($this->initialPlace === null) {
            throw new WorkflowException("Workflow '{$this->name}' requires an initial place.");
        }

        $places = $this->explicitPlaces !== []
            ? $this->explicitPlaces
            : $this->collectPlaces($this->initialPlace);

        return new WorkflowDefinition(
            name: $this->name,
            places: $places,
            initialPlace: $this->initialPlace,
            transitions: $this->transitions,
            enumClass: $this->enumClass,
        );
    }

    private function appendExplicitPlace(string|BackedEnum $place): void
    {
        $normalized = WorkflowDefinition::extractPlaceAndEnum($place, $this->enumClass);
        if (!in_array($normalized, $this->explicitPlaces, true)) {
            $this->explicitPlaces[] = $normalized;
        }
    }

    /**
     * @return list<string>
     */
    private function collectPlaces(string $initialPlace): array
    {
        $places = [$initialPlace];

        foreach ($this->transitions as $transition) {
            foreach ($transition->from as $fromPlace) {
                if (!in_array($fromPlace, $places, true)) {
                    $places[] = $fromPlace;
                }
            }

            if (!in_array($transition->to, $places, true)) {
                $places[] = $transition->to;
            }
        }

        return $places;
    }
}
