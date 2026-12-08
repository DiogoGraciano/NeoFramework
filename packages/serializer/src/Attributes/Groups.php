<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Attributes;

use Attribute;
use InvalidArgumentException;

/** Define os grupos de serialização nos quais a propriedade ou getter é incluído. */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class Groups
{
    /** @var list<string> */
    public array $groups;

    /**
     * @param string|array<array-key, string> $groups
     */
    public function __construct(string|array $groups)
    {
        $list = array_values(is_array($groups) ? $groups : [$groups]);
        foreach ($list as $group) {
            if ($group === '') {
                throw new InvalidArgumentException('Group name cannot be empty.');
            }
        }

        $this->groups = array_values(array_unique($list));
    }
}
