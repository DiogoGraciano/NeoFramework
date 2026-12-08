<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Exceptions;

use Throwable;

/** Exceção lançada quando uma transição solicitada não existe ou é bloqueada. */
final class TransitionNotAllowedException extends WorkflowException
{
    public function __construct(
        public readonly string $transition,
        public readonly string $fromState,
        public readonly ?string $blockReason = null,
        string $message = '',
        int $code = 0,
        ?Throwable $previous = null,
    ) {
        if ($message === '') {
            $message = $blockReason !== null && $blockReason !== ''
                ? sprintf('Transition "%s" from state "%s" is not allowed: %s', $transition, $fromState, $blockReason)
                : sprintf('Transition "%s" from state "%s" is not allowed.', $transition, $fromState);
        }

        parent::__construct($message, $code, $previous);
    }
}
