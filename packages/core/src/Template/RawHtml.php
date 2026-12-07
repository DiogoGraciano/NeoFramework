<?php
declare(strict_types=1);

namespace NeoFramework\Core\Template;

/** Marks trusted HTML so Template auto-escaping outputs it verbatim. */
final readonly class RawHtml implements \Stringable
{
    public function __construct(public string $html)
    {
    }

    public static function of(string $html): self
    {
        return new self($html);
    }

    public function __toString(): string
    {
        return $this->html;
    }
}
