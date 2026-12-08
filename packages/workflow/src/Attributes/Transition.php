<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Attributes;

use Attribute;
use BackedEnum;
use InvalidArgumentException;

/** Declara uma transição de estado em uma classe de entidade ou definição de workflow. */
#[Attribute(Attribute::TARGET_CLASS | Attribute::IS_REPEATABLE)]
final readonly class Transition
{
    /** @var list<string|BackedEnum> */
    public array $from;

    /**
     * @param string|BackedEnum|array<array-key,string|BackedEnum> $from
     */
    public function __construct(
        public string $name,
        string|BackedEnum|array $from,
        public string|BackedEnum $to,
        public ?string $ability = null,
        public ?string $guardMethod = null,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Transition name cannot be empty.');
        }

        $fromList = is_array($from) ? array_values($from) : [$from];
        if ($fromList === []) {
            throw new InvalidArgumentException("Transition '{$name}' must define at least one source state.");
        }

        $this->from = $fromList;
    }
}
