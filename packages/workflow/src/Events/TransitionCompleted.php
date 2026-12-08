<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Events;

use NeoFramework\Core\Auth\IdentityInterface;

/** Disparado após a conclusão integral de uma transição de estado. */
final readonly class TransitionCompleted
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
