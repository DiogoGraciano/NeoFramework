<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Exporters;

use NeoFramework\Workflow\WorkflowDefinition;

/** Exporta uma WorkflowDefinition no formato Graphviz DOT (`digraph`). */
final class GraphvizExporter
{
    public function export(WorkflowDefinition $definition): string
    {
        $graphName = $this->formatGraphId($definition->name);
        $hasOutgoing = [];
        foreach ($definition->transitions as $transition) {
            foreach ($transition->from as $fromPlace) {
                $hasOutgoing[$fromPlace] = true;
            }
        }

        $lines = [
            sprintf('digraph %s {', $graphName),
            '    rankdir=LR;',
        ];

        foreach ($definition->places as $place) {
            $attributes = ['shape' => isset($hasOutgoing[$place]) ? 'circle' : 'doublecircle'];
            if ($place === $definition->initialPlace) {
                $attributes['style'] = 'bold';
            }

            $attrList = [];
            foreach ($attributes as $key => $value) {
                $attrList[] = sprintf('%s=%s', $key, $value);
            }

            $lines[] = sprintf(
                '    "%s" [%s];',
                $this->escapeDot($place),
                implode(', ', $attrList),
            );
        }

        foreach ($definition->transitions as $transition) {
            foreach ($transition->from as $fromPlace) {
                $lines[] = sprintf(
                    '    "%s" -> "%s" [label="%s"];',
                    $this->escapeDot($fromPlace),
                    $this->escapeDot($transition->to),
                    $this->escapeDot($transition->name),
                );
            }
        }

        $lines[] = '}';

        return implode("\n", $lines) . "\n";
    }

    private function formatGraphId(string $name): string
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/', $name) === 1) {
            return $name;
        }

        return '"' . $this->escapeDot($name) . '"';
    }

    private function escapeDot(string $value): string
    {
        return str_replace(['\\', '"', "\r", "\n"], ['\\\\', '\\"', '', '\\n'], $value);
    }
}
