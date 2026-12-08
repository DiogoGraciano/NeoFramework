<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Attributes;

use Attribute;
use InvalidArgumentException;

/** Define o nome da chave serializada para a propriedade ou getter. */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class SerializedName
{
    public function __construct(public string $name)
    {
        if ($name === '') {
            throw new InvalidArgumentException('Serialized name cannot be empty.');
        }
    }
}
