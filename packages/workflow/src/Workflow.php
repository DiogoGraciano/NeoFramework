<?php
declare(strict_types=1);

namespace NeoFramework\Workflow;

use BackedEnum;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyRegistry;
use NeoFramework\Workflow\Events\TransitionCompleted;
use NeoFramework\Workflow\Events\TransitionEntered;
use NeoFramework\Workflow\Events\TransitionGuarded;
use NeoFramework\Workflow\Events\TransitionLeave;
use NeoFramework\Workflow\Exceptions\TransitionNotAllowedException;
use Psr\EventDispatcher\EventDispatcherInterface;

/** Orquestra validação, autorização, guards, alteração de estado e eventos PSR-14 de um workflow. */
final class Workflow
{
    private readonly MarkingStoreInterface $markingStore;

    public function __construct(
        private readonly WorkflowDefinition $definition,
        ?MarkingStoreInterface $markingStore = null,
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly ?PolicyRegistry $policies = null,
    ) {
        $this->markingStore = $markingStore ?? new PropertyMarkingStore(enumClass: $this->definition->enumClass);
    }

    /**
     * @param array<string,mixed> $context
     */
    public function can(
        object $subject,
        string $transition,
        ?IdentityInterface $identity = null,
        array $context = [],
    ): bool {
        return $this->evaluate($subject, $transition, $identity, $context)['allowed'];
    }

    /**
     * @param array<string,mixed> $context
     */
    public function apply(
        object $subject,
        string $transition,
        ?IdentityInterface $identity = null,
        array $context = [],
    ): void {
        $result = $this->evaluate($subject, $transition, $identity, $context);
        if (!$result['allowed'] || $result['transition'] === null) {
            throw new TransitionNotAllowedException(
                transition: $transition,
                fromState: $result['from'],
                blockReason: $result['reason'],
            );
        }

        $transitionDef = $result['transition'];
        $from = $result['from'];
        $to = $transitionDef->to;

        $this->dispatch(new TransitionLeave(
            workflowName: $this->definition->name,
            transition: $transition,
            subject: $subject,
            from: $from,
            to: $to,
            identity: $identity,
            context: $context,
        ));

        $nextMarking = $this->definition->enumClass !== null
            ? WorkflowDefinition::hydrateEnum($this->definition->enumClass, $to)
            : $to;

        $this->markingStore->setMarking($subject, $nextMarking, $context);

        $this->dispatch(new TransitionEntered(
            workflowName: $this->definition->name,
            transition: $transition,
            subject: $subject,
            from: $from,
            to: $to,
            identity: $identity,
            context: $context,
        ));

        $this->dispatch(new TransitionCompleted(
            workflowName: $this->definition->name,
            transition: $transition,
            subject: $subject,
            from: $from,
            to: $to,
            identity: $identity,
            context: $context,
        ));
    }

    /**
     * @param array<string,mixed> $context
     * @return list<TransitionDefinition>
     */
    public function enabledTransitions(
        object $subject,
        ?IdentityInterface $identity = null,
        array $context = [],
    ): array {
        $enabled = [];

        foreach ($this->definition->transitions as $name => $transition) {
            if ($this->can($subject, $name, $identity, $context)) {
                $enabled[] = $transition;
            }
        }

        return $enabled;
    }

    public function marking(object $subject): string|BackedEnum
    {
        return $this->markingStore->getMarking($subject);
    }

    public function definition(): WorkflowDefinition
    {
        return $this->definition;
    }

    /**
     * @param array<string,mixed> $context
     * @return array{allowed: bool, transition: ?TransitionDefinition, from: string, reason: ?string}
     */
    private function evaluate(
        object $subject,
        string $transition,
        ?IdentityInterface $identity,
        array $context,
    ): array {
        $from = WorkflowDefinition::normalizePlace($this->markingStore->getMarking($subject));
        $transitionDef = $this->definition->transition($transition);

        if ($transitionDef === null) {
            return [
                'allowed' => false,
                'transition' => null,
                'from' => $from,
                'reason' => "Transition '{$transition}' does not exist in workflow '{$this->definition->name}'.",
            ];
        }

        if (!in_array($from, $transitionDef->from, true)) {
            return [
                'allowed' => false,
                'transition' => $transitionDef,
                'from' => $from,
                'reason' => "Current state '{$from}' cannot execute transition '{$transition}'.",
            ];
        }

        if ($transitionDef->ability !== null) {
            $abilityReason = $this->checkAbility($transitionDef->ability, $identity, $subject);
            if ($abilityReason !== null) {
                return [
                    'allowed' => false,
                    'transition' => $transitionDef,
                    'from' => $from,
                    'reason' => $abilityReason,
                ];
            }
        }

        if (!$transitionDef->allowsByGuard($subject, $identity, $context)) {
            return [
                'allowed' => false,
                'transition' => $transitionDef,
                'from' => $from,
                'reason' => "Transition '{$transition}' blocked by guard callable.",
            ];
        }

        if ($this->dispatcher !== null) {
            $guardEvent = new TransitionGuarded(
                workflowName: $this->definition->name,
                transition: $transition,
                subject: $subject,
                from: $from,
                to: $transitionDef->to,
                identity: $identity,
                context: $context,
            );
            $this->dispatcher->dispatch($guardEvent);

            if ($guardEvent->isBlocked()) {
                return [
                    'allowed' => false,
                    'transition' => $transitionDef,
                    'from' => $from,
                    'reason' => $guardEvent->reason() ?? 'Blocked by guard',
                ];
            }
        }

        return [
            'allowed' => true,
            'transition' => $transitionDef,
            'from' => $from,
            'reason' => null,
        ];
    }

    private function checkAbility(string $ability, ?IdentityInterface $identity, object $subject): ?string
    {
        if ($identity === null) {
            return "Authentication required for ability '{$ability}'.";
        }

        if ($this->policies === null) {
            return "No PolicyRegistry configured to authorize ability '{$ability}'.";
        }

        if (!$this->policies->allows($ability, $identity, $subject)) {
            return sprintf('Identity "%s" is not authorized for ability "%s".', $identity->id(), $ability);
        }

        return null;
    }

    private function dispatch(object $event): void
    {
        $this->dispatcher?->dispatch($event);
    }
}
