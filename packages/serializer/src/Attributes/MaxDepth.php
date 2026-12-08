<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Attributes;

use Attribute;
use InvalidArgumentException;

/** Limita a profundidade máxima de recursão a partir da propriedade ou getter anotado. */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class MaxDepth
{
    public function __construct(public int $depth)
    {
        if ($depth < 0) {
            throw new InvalidArgumentException('MaxDepth must be zero or positive.');
        }
    }
}
