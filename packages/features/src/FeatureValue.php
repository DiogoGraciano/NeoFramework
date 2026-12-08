<?php
declare(strict_types=1);

namespace NeoFramework\Features;

/** Resolved value and activation state of a feature flag. */
final readonly class FeatureValue
{
    public bool $active;

    public function __construct(
        public mixed $value,
        ?bool $active = null,
    ) {
        $this->active = $active ?? ($value !== false && $value !== null);
    }
}
