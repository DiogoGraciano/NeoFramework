<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Tests;

use NeoFramework\Workflow\Exporters\GraphvizExporter;
use NeoFramework\Workflow\Exporters\MermaidExporter;
use NeoFramework\Workflow\WorkflowBuilder;
use PHPUnit\Framework\TestCase;

final class ExportersTest extends TestCase
{
    public function testMermaidExporterOutputsStateDiagramV2(): void
    {
        $definition = WorkflowBuilder::create('order')
            ->initial(OrderStatus::Draft)
            ->places(OrderStatus::cases())
            ->transition('pay', OrderStatus::Draft, OrderStatus::Paid)
            ->transition('ship', OrderStatus::Paid, OrderStatus::Shipped)
            ->transition('cancel', [OrderStatus::Draft, OrderStatus::Paid], OrderStatus::Cancelled)
            ->build();

        $output = (new MermaidExporter())->export($definition);

        $expected = implode("\n", [
            'stateDiagram-v2',
            '    [*] --> draft',
            '    draft --> paid : pay',
            '    paid --> shipped : ship',
            '    draft --> cancelled : cancel',
            '    paid --> cancelled : cancel',
        ]) . "\n";

        self::assertSame($expected, $output);
    }

    public function testMermaidExporterAliasesPlacesWithSpacesAndIncludesIsolatedPlaces(): void
    {
        $definition = WorkflowBuilder::create('review')
            ->initial('in review')
            ->places(['in review', 'published', 'archived'])
            ->transition('publish', 'in review', 'published')
            ->build();

        $output = (new MermaidExporter())->export($definition);

        self::assertStringStartsWith("stateDiagram-v2\n", $output);
        self::assertStringContainsString('state "in review" as in_review', $output);
        self::assertStringContainsString('[*] --> in_review', $output);
        self::assertStringContainsString('in_review --> published : publish', $output);
        self::assertStringContainsString('    archived', $output);
    }

    public function testGraphvizExporterOutputsDigraph(): void
    {
        $definition = WorkflowBuilder::create('order')
            ->initial(OrderStatus::Draft)
            ->places(OrderStatus::cases())
            ->transition('pay', OrderStatus::Draft, OrderStatus::Paid)
            ->transition('ship', OrderStatus::Paid, OrderStatus::Shipped)
            ->transition('cancel', [OrderStatus::Draft, OrderStatus::Paid], OrderStatus::Cancelled)
            ->build();

        $output = (new GraphvizExporter())->export($definition);

        $expected = implode("\n", [
            'digraph order {',
            '    rankdir=LR;',
            '    "draft" [shape=circle, style=bold];',
            '    "paid" [shape=circle];',
            '    "shipped" [shape=doublecircle];',
            '    "cancelled" [shape=doublecircle];',
            '    "draft" -> "paid" [label="pay"];',
            '    "paid" -> "shipped" [label="ship"];',
            '    "draft" -> "cancelled" [label="cancel"];',
            '    "paid" -> "cancelled" [label="cancel"];',
            '}',
        ]) . "\n";

        self::assertSame($expected, $output);
    }

    public function testGraphvizExporterQuotesHyphenatedGraphName(): void
    {
        $definition = WorkflowBuilder::create('order-flow')
            ->initial('draft')
            ->transition('submit', 'draft', 'submitted')
            ->build();

        $output = (new GraphvizExporter())->export($definition);

        self::assertStringStartsWith('digraph "order-flow" {', $output);
        self::assertStringContainsString('"draft" -> "submitted" [label="submit"];', $output);
        self::assertStringEndsWith("}\n", $output);
    }
}
