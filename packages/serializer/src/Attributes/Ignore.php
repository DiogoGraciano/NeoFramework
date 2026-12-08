<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Attributes;

use Attribute;

/** Exclui a propriedade ou método da serialização e do schema OpenAPI. */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class Ignore
{
}
