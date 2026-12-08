<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Attributes;

use Attribute;
use InvalidArgumentException;

/** Define o formato de data utilizado ao normalizar valores DateTimeInterface. */
#[Attribute(Attribute::TARGET_PROPERTY | Attribute::TARGET_METHOD | Attribute::TARGET_PARAMETER)]
final readonly class DateFormat
{
    public function __construct(public string $format)
    {
        if ($format === '') {
            throw new InvalidArgumentException('DateFormat cannot be empty.');
        }
    }
}
