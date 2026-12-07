<?php

declare(strict_types=1);

namespace NeoFramework\Core\Validator\Rules;

use Diogodg\Neoorm\Query\Database;
use Diogodg\Neoorm\Query\Expr\ColumnRef;
use Diogodg\Neoorm\Query\Table;
use Respect\Validation\Rules\Core\Simple;
use function Diogodg\Neoorm\Query\eq;

/**
 * O valor já existe na coluna — o oposto de {@see UniqueDb}.
 *
 * Aceita instâncias `Table`/`ColumnRef` (em validação programática) ou o
 * par `(class-string<Table>, string $column)` (compatível com `#[Rule]`):
 *
 * ```php
 * #[Rule('existsDb', [StateTable::class, 'id'])]
 * public int $stateId,
 * ```
 */
class ExistsDb extends Simple
{
    /** @var Table<object> */
    private readonly Table $table;

    /** @var ColumnRef<mixed> */
    private readonly ColumnRef $column;

    /**
     * @param Table<object>|class-string<Table<object>> $table
     * @param ColumnRef<mixed>|string $column
     */
    public function __construct(
        Table|string $table,
        ColumnRef|string $column,
        private readonly ?Database $database = null,
    ) {
        $resolvedTable = is_string($table) ? new $table() : $table;
        $this->table = $resolvedTable;
        $this->column = is_string($column) ? $resolvedTable->columnRef($column) : $column;
    }

    public function isValid(mixed $input): bool
    {
        if ($input === null) {
            return false;
        }

        $database = $this->database ?? Database::fromConfig();

        return $database->select()->from($this->table)->where(eq($this->column, $input))->count() > 0;
    }
}
