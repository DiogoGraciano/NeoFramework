<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Events;

use NeoFramework\Core\Auth\IdentityInterface;

/** Disparado imediatamente antes de o sujeito deixar o estado atual. */
final readonly class TransitionLeave
{
    /**
     * @param array<string,mixed> $context
     */
    public function __construct(
        public string $workflowName,
        public string $transition,
        public object $subject,
        public string $from,
        public string $to,
        public ?IdentityInterface $identity = null,
        public array $context = [],
    ) {
    }
}
