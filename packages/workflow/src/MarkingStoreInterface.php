<?php
declare(strict_types=1);

namespace NeoFramework\Workflow;

use BackedEnum;

/** Contrato para leitura e gravação do estado atual (marking) em um sujeito do workflow. */
interface MarkingStoreInterface
{
    public function getMarking(object $subject): string|BackedEnum;

    /**
     * @param array<string,mixed> $context
     */
    public function setMarking(object $subject, string|BackedEnum $marking, array $context = []): void;
}
