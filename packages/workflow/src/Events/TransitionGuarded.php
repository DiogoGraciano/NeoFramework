<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Events;

use NeoFramework\Core\Auth\IdentityInterface;
use Psr\EventDispatcher\StoppableEventInterface;

/** Disparado antes de uma transição para permitir bloqueio dinâmico por listeners PSR-14. */
final class TransitionGuarded implements StoppableEventInterface
{
    private bool $blocked = false;

    private ?string $blockReason = null;

    /**
     * @param array<string,mixed> $context
     */
    public function __construct(
        public readonly string $workflowName,
        public readonly string $transition,
        public readonly object $subject,
        public readonly string $from,
        public readonly string $to,
        public readonly ?IdentityInterface $identity = null,
        public readonly array $context = [],
    ) {
    }

    public function block(string $reason = 'Blocked by guard'): void
    {
        $this->blocked = true;
        $this->blockReason = $reason;
    }

    public function isBlocked(): bool
    {
        return $this->blocked;
    }

    public function reason(): ?string
    {
        return $this->blockReason;
    }

    public function isPropagationStopped(): bool
    {
        return $this->blocked;
    }
}
