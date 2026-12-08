<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Exporters;

use NeoFramework\Workflow\WorkflowDefinition;

/** Exporta uma WorkflowDefinition no formato Mermaid `stateDiagram-v2`. */
final class MermaidExporter
{
    public function export(WorkflowDefinition $definition): string
    {
        $aliases = $this->buildAliases($definition->places);
        $lines = ['stateDiagram-v2'];

        foreach ($definition->places as $place) {
            $alias = $aliases[$place];
            if ($alias !== $place) {
                $lines[] = sprintf('    state "%s" as %s', $this->escapeLabel($place), $alias);
            }
        }

        $lines[] = sprintf('    [*] --> %s', $aliases[$definition->initialPlace]);

        $referencedPlaces = [$definition->initialPlace => true];
        foreach ($definition->transitions as $transition) {
            $toAlias = $aliases[$transition->to];
            $referencedPlaces[$transition->to] = true;

            foreach ($transition->from as $fromPlace) {
                $referencedPlaces[$fromPlace] = true;
                $lines[] = sprintf(
                    '    %s --> %s : %s',
                    $aliases[$fromPlace],
                    $toAlias,
                    $this->escapeLabel($transition->name),
                );
            }
        }

        foreach ($definition->places as $place) {
            if (!isset($referencedPlaces[$place])) {
                $lines[] = sprintf('    %s', $aliases[$place]);
            }
        }

        return implode("\n", $lines) . "\n";
    }

    /**
     * @param list<string> $places
     * @return array<string,string>
     */
    private function buildAliases(array $places): array
    {
        $aliases = [];
        $used = [];

        foreach ($places as $place) {
            $base = preg_match('/^[A-Za-z0-9_-]+$/', $place) === 1
                ? $place
                : trim((string) preg_replace('/[^A-Za-z0-9_]+/', '_', $place), '_');

            if ($base === '') {
                $base = 'state';
            }

            $candidate = $base;
            $suffix = 2;
            while (isset($used[$candidate])) {
                $candidate = $base . '_' . $suffix;
                $suffix++;
            }

            $aliases[$place] = $candidate;
            $used[$candidate] = true;
        }

        return $aliases;
    }

    private function escapeLabel(string $label): string
    {
        return str_replace(["\r", "\n", '"'], [' ', ' ', "'"], $label);
    }
}
