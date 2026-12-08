<?php
declare(strict_types=1);

namespace NeoFramework\Workflow;

use InvalidArgumentException;
use NeoFramework\Workflow\Exceptions\WorkflowException;

/** Registro central para resolução de workflows por nome ou classe de sujeito. */
final class WorkflowRegistry
{
    /** @var array<string,Workflow> */
    private array $workflows = [];

    /** @var array<string,list<string>> */
    private array $subjects = [];

    /**
     * @param class-string|list<class-string> $subjects
     */
    public function add(Workflow $workflow, string|array $subjects = []): self
    {
        $name = $workflow->definition()->name;
        $this->workflows[$name] = $workflow;

        $subjectClasses = is_array($subjects) ? $subjects : [$subjects];
        foreach ($subjectClasses as $subjectClass) {
            if ($subjectClass === '') {
                throw new InvalidArgumentException('Subject class name cannot be empty.');
            }

            $registered = $this->subjects[$subjectClass] ?? [];
            if (!in_array($name, $registered, true)) {
                $registered[] = $name;
                $this->subjects[$subjectClass] = $registered;
            }
        }

        return $this;
    }

    public function has(string $name): bool
    {
        return isset($this->workflows[$name]);
    }

    public function get(string $name): Workflow
    {
        return $this->workflows[$name] ?? throw new WorkflowException("Workflow '{$name}' is not registered.");
    }

    public function forSubject(object|string $subject, ?string $workflowName = null): Workflow
    {
        $class = is_object($subject) ? $subject::class : $subject;
        $matchedNames = $this->resolveSubjectWorkflowNames($class);

        if ($workflowName !== null) {
            if (!in_array($workflowName, $matchedNames, true)) {
                throw new WorkflowException("Workflow '{$workflowName}' is not registered for subject '{$class}'.");
            }

            return $this->get($workflowName);
        }

        if ($matchedNames === []) {
            throw new WorkflowException("No workflow registered for subject '{$class}'.");
        }

        if (count($matchedNames) > 1) {
            throw new WorkflowException(sprintf(
                'Multiple workflows (%s) match subject "%s"; specify a workflow name.',
                implode(', ', $matchedNames),
                $class,
            ));
        }

        return $this->get($matchedNames[0]);
    }

    /**
     * @return array<string,Workflow>
     */
    public function all(): array
    {
        return $this->workflows;
    }

    /**
     * @return list<string>
     */
    private function resolveSubjectWorkflowNames(string $class): array
    {
        if (isset($this->subjects[$class])) {
            return $this->subjects[$class];
        }

        $matched = [];
        foreach ($this->subjects as $registeredClass => $names) {
            if (is_a($class, $registeredClass, true)) {
                foreach ($names as $name) {
                    if (!in_array($name, $matched, true)) {
                        $matched[] = $name;
                    }
                }
            }
        }

        return $matched;
    }
}
