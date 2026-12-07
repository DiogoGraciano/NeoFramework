<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Dialect;

use Diogodg\Neoorm\Migrations\Exception\MigrationException;
use Diogodg\Neoorm\Migrations\Exception\UnsupportedOperationException;
use Diogodg\Neoorm\Migrations\Operation\AddCheckConstraint;
use Diogodg\Neoorm\Migrations\Operation\AddColumn;
use Diogodg\Neoorm\Migrations\Operation\AddForeignKey;
use Diogodg\Neoorm\Migrations\Operation\AddPrimaryKey;
use Diogodg\Neoorm\Migrations\Operation\AddUniqueConstraint;
use Diogodg\Neoorm\Migrations\Operation\AlterColumn;
use Diogodg\Neoorm\Migrations\Operation\CreateIndex;
use Diogodg\Neoorm\Migrations\Operation\CreateTable;
use Diogodg\Neoorm\Migrations\Operation\DropCheckConstraint;
use Diogodg\Neoorm\Migrations\Operation\DropColumn;
use Diogodg\Neoorm\Migrations\Operation\DropForeignKey;
use Diogodg\Neoorm\Migrations\Operation\DropIndex;
use Diogodg\Neoorm\Migrations\Operation\DropPrimaryKey;
use Diogodg\Neoorm\Migrations\Operation\DropTable;
use Diogodg\Neoorm\Migrations\Operation\DropUniqueConstraint;
use Diogodg\Neoorm\Migrations\Operation\RenameColumn;
use Diogodg\Neoorm\Migrations\Operation\RenameTable;
use Diogodg\Neoorm\Migrations\Operation\SetTableComment;
use Diogodg\Neoorm\Migrations\Operation\SetTableOptions;
use Diogodg\Neoorm\Schema\ColumnDefinition;
use Diogodg\Neoorm\Schema\PrimaryKeyDefinition;
use Diogodg\Neoorm\Schema\SchemaDefinition;
use Diogodg\Neoorm\Schema\TableDefinition;
use Diogodg\Neoorm\Schema\TableOptions;
use Diogodg\Neoorm\Schema\Type\TypeName;
use Diogodg\Neoorm\Schema\Type\TypeSpec;

/**
 * Gerador de DDL e suporte DML do SQLite 3 (3.35+).
 *
 * Particularidades reais do SQLite tratadas explicitamente aqui:
 *
 * 1. `AUTOINCREMENT` só é aceito em `INTEGER PRIMARY KEY AUTOINCREMENT` inline na coluna —
 *    não funciona em `BIGINT` nem em `PRIMARY KEY (...)` separado no fim do CREATE TABLE.
 * 2. `FOREIGN KEY` e `CHECK` declarados numa tabela nova são emitidos inline no `CREATE TABLE`,
 *    porque o SQLite não possui `ALTER TABLE ... ADD CONSTRAINT`.
 * 3. `UNIQUE` é compilado como `CREATE UNIQUE INDEX` / `DROP INDEX`, que o SQLite aplica com a
 *    mesma semântica de unicidade e permite adicionar e remover em tabelas existentes.
 * 4. `ALTER TABLE` no SQLite não suporta alterar coluna nem adicionar/remover PK, FK ou CHECK
 *    em tabelas existentes; essas operações falham com `UnsupportedOperationException` em vez
 *    de emitir SQL inválido ou mentir que a mudança foi aplicada.
 * 5. `PRAGMA foreign_keys = ON` é habilitado em toda sessão de consulta e migração.
 */
final class SqliteDialect extends AbstractDialect
{
    public function name(): string
    {
        return 'sqlite';
    }

    public function maxIdentifierLength(): int
    {
        return 63;
    }

    public function supportsTransactionalDdl(): bool
    {
        return true;
    }

    public function sessionSetup(): array
    {
        return ['PRAGMA foreign_keys = ON'];
    }

    public function connectionSetup(): array
    {
        return ['PRAGMA foreign_keys = ON'];
    }

    /**
     * Descarta `options` (engine/collation) e comentários de tabela/coluna, que o catálogo do
     * SQLite não armazena — evitando drift espúrio em `db:check` e `migration:generate`.
     */
    public function normalizeForStorage(SchemaDefinition $schema): SchemaDefinition
    {
        $tables = [];

        foreach ($schema->tables as $table) {
            $columns = [];
            foreach ($table->getColumns() as $column) {
                $columns[] = ($column->comment === null && $column->collation === null)
                    ? $column
                    : new ColumnDefinition(
                        name: $column->name,
                        type: $column->type,
                        notNull: $column->notNull,
                        default: $column->default,
                        autoIncrement: $column->autoIncrement,
                        comment: null,
                        collation: null,
                    );
            }

            $tables[] = new TableDefinition(
                name: $table->name,
                columns: $columns,
                primaryKey: $table->primaryKey,
                uniqueConstraints: array_values($table->uniqueConstraints),
                indexes: array_values($table->indexes),
                foreignKeys: array_values($table->foreignKeys),
                checks: array_values($table->checks),
                comment: null,
                options: new TableOptions(),
            );
        }

        return new SchemaDefinition($tables);
    }

    protected function wrapIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    protected function wrapString(string $value): string
    {
        return "'" . str_replace("'", "''", $value) . "'";
    }

    protected function renderBoolean(bool $value): string
    {
        return $value ? '1' : '0';
    }

    // ----------------------------------------------------------------- tipos

    public function renderType(TypeSpec $type): string
    {
        if ($this->checkType($type) !== null) {
            $this->rejectType($type);
        }

        $name = $type->name;

        $rendered = match ($name) {
            TypeName::Int => 'INTEGER',
            TypeName::Float => 'REAL',
            default => $name->value,
        };

        if ($type->precision !== null && $name->acceptsPrecision()) {
            if ($name === TypeName::Decimal) {
                return $rendered . '(' . $type->precision . ',' . ($type->scale ?? 0) . ')';
            }

            return $rendered;
        }

        if ($type->length !== null && $name->acceptsLength()) {
            return $rendered . '(' . $type->length . ')';
        }

        return $rendered;
    }

    // --------------------------------------------------------------- colunas

    protected function renderColumn(ColumnDefinition $column): string
    {
        return $this->renderColumnDefinition($column, false);
    }

    private function renderColumnDefinition(ColumnDefinition $column, bool $inlineAutoIncrementPk): string
    {
        if ($column->collation !== null) {
            throw new MigrationException(
                "Coluna '{$column->name}': collation por coluna não é suportada no SQLite por esta biblioteca.",
            );
        }

        if ($inlineAutoIncrementPk) {
            // SQLite exige exatamente `INTEGER PRIMARY KEY AUTOINCREMENT` para rowid autoincremental.
            return $this->quoteIdentifier($column->name) . ' INTEGER PRIMARY KEY AUTOINCREMENT';
        }

        $parts = [$this->quoteIdentifier($column->name), $this->renderType($column->type)];

        if ($column->notNull) {
            $parts[] = 'NOT NULL';
        }

        if (!$column->autoIncrement) {
            $default = $this->renderDefault($column->default);
            if ($default !== null) {
                $parts[] = $default;
            }
        }

        return implode(' ', $parts);
    }

    protected function inlinePrimaryKey(PrimaryKeyDefinition $primaryKey): string
    {
        return 'CONSTRAINT ' . $this->quoteIdentifier($primaryKey->name) . ' '
            . $this->primaryKeyBody($primaryKey);
    }

    // ------------------------------------------------------------- operações

    protected function compileCreateTable(CreateTable $operation): array
    {
        $table = $operation->table;
        $autoIncPkColumn = $this->singleAutoIncrementPrimaryKeyColumn($table);

        $lines = [];
        foreach ($table->columns as $column) {
            $lines[] = "\t" . $this->renderColumnDefinition(
                $column,
                $autoIncPkColumn !== null && $column->name === $autoIncPkColumn,
            );
        }

        if ($table->primaryKey !== null && $autoIncPkColumn === null) {
            $lines[] = "\t" . $this->inlinePrimaryKey($table->primaryKey);
        }

        foreach ($table->checks as $check) {
            $lines[] = "\tCONSTRAINT " . $this->quoteIdentifier($check->name)
                . ' CHECK (' . $check->expression . ')';
        }

        foreach ($table->foreignKeys as $foreignKey) {
            $lines[] = "\tCONSTRAINT " . $this->quoteIdentifier($foreignKey->name)
                . ' ' . $this->foreignKeyBody($foreignKey);
        }

        $sql = 'CREATE TABLE ';
        if ($operation->ifNotExists) {
            $sql .= 'IF NOT EXISTS ';
        }
        $sql .= $this->quoteIdentifier($table->name) . " (\n" . implode(",\n", $lines) . "\n)";

        return [$sql];
    }

    protected function compileDropTable(DropTable $operation): array
    {
        return ['DROP TABLE ' . $this->quoteIdentifier($operation->table)];
    }

    protected function compileRenameTable(RenameTable $operation): array
    {
        return [$this->alterTable($operation->from) . ' RENAME TO ' . $this->quoteIdentifier($operation->to)];
    }

    protected function compileSetTableComment(SetTableComment $operation): array
    {
        return [];
    }

    protected function compileSetTableOptions(SetTableOptions $operation): array
    {
        return [];
    }

    protected function compileAddColumn(AddColumn $operation): array
    {
        return [
            $this->alterTable($operation->table) . ' ADD COLUMN ' . $this->renderColumn($operation->column),
        ];
    }

    protected function compileDropColumn(DropColumn $operation): array
    {
        return [
            $this->alterTable($operation->table)
            . ' DROP COLUMN ' . $this->quoteIdentifier($operation->column),
        ];
    }

    protected function compileRenameColumn(RenameColumn $operation): array
    {
        return [
            $this->alterTable($operation->table)
            . ' RENAME COLUMN ' . $this->quoteIdentifier($operation->from)
            . ' TO ' . $this->quoteIdentifier($operation->to),
        ];
    }

    protected function compileAlterColumn(AlterColumn $operation): array
    {
        if ($operation->changes->isEmpty()) {
            return [];
        }

        // Mudança apenas de comentário não existe no SQLite.
        if (
            !$operation->changes->type
            && !$operation->changes->notNull
            && !$operation->changes->default
            && !$operation->changes->autoIncrement
            && !$operation->changes->collation
        ) {
            return [];
        }

        throw new UnsupportedOperationException(
            "SQLite não suporta ALTER COLUMN em tabelas existentes ({$operation->table}.{$operation->to->name}). "
            . 'Recrie a tabela em uma migração manual (CREATE TABLE temporária, INSERT SELECT, DROP TABLE, RENAME TO).',
        );
    }

    protected function compileAddPrimaryKey(AddPrimaryKey $operation): array
    {
        throw new UnsupportedOperationException(
            "SQLite não suporta ADD PRIMARY KEY em tabelas existentes ({$operation->table}). "
            . 'Defina a chave primária no CREATE TABLE ou recrie a tabela em uma migração manual.',
        );
    }

    protected function compileDropPrimaryKey(DropPrimaryKey $operation): array
    {
        throw new UnsupportedOperationException(
            "SQLite não suporta DROP PRIMARY KEY em tabelas existentes ({$operation->table}). "
            . 'Recrie a tabela em uma migração manual.',
        );
    }

    protected function compileAddUniqueConstraint(AddUniqueConstraint $operation): array
    {
        return [
            'CREATE UNIQUE INDEX ' . $this->quoteIdentifier($operation->constraint->name)
            . ' ON ' . $this->quoteIdentifier($operation->table)
            . ' (' . $this->columnList($operation->constraint->columns) . ')',
        ];
    }

    protected function compileDropUniqueConstraint(DropUniqueConstraint $operation): array
    {
        return ['DROP INDEX ' . $this->quoteIdentifier($operation->name)];
    }

    protected function compileCreateIndex(CreateIndex $operation): array
    {
        $index = $operation->index;

        $sql = 'CREATE ' . ($index->unique ? 'UNIQUE INDEX ' : 'INDEX ')
            . $this->quoteIdentifier($index->name)
            . ' ON ' . $this->quoteIdentifier($operation->table)
            . ' (' . $this->columnList($index->columns) . ')';

        return [$sql];
    }

    protected function compileDropIndex(DropIndex $operation): array
    {
        return ['DROP INDEX ' . $this->quoteIdentifier($operation->name)];
    }

    protected function compileAddForeignKey(AddForeignKey $operation): array
    {
        throw new UnsupportedOperationException(
            "SQLite não suporta ADD FOREIGN KEY em tabelas existentes ({$operation->table}.{$operation->foreignKey->name}). "
            . 'Foreign keys são emitidas inline em CREATE TABLE; para alterar uma tabela existente, recrie-a em uma migração manual.',
        );
    }

    protected function compileDropForeignKey(DropForeignKey $operation): array
    {
        throw new UnsupportedOperationException(
            "SQLite não suporta DROP FOREIGN KEY em tabelas existentes ({$operation->table}.{$operation->name}). "
            . 'Recrie a tabela em uma migração manual.',
        );
    }

    protected function compileAddCheckConstraint(AddCheckConstraint $operation): array
    {
        throw new UnsupportedOperationException(
            "SQLite não suporta ADD CHECK em tabelas existentes ({$operation->table}.{$operation->check->name}). "
            . 'Checks são emitidos inline em CREATE TABLE; para alterar uma tabela existente, recrie-a em uma migração manual.',
        );
    }

    protected function compileDropCheckConstraint(DropCheckConstraint $operation): array
    {
        throw new UnsupportedOperationException(
            "SQLite não suporta DROP CHECK em tabelas existentes ({$operation->table}.{$operation->name}). "
            . 'Recrie a tabela em uma migração manual.',
        );
    }

    // ------------------------------------------------------------------- DML

    public function limitOffsetClause(?string $limitPlaceholder, ?string $offsetPlaceholder): string
    {
        if ($limitPlaceholder === null && $offsetPlaceholder === null) {
            return '';
        }

        if ($limitPlaceholder === null) {
            return 'LIMIT -1 OFFSET ' . $offsetPlaceholder;
        }

        if ($offsetPlaceholder === null) {
            return 'LIMIT ' . $limitPlaceholder;
        }

        return 'LIMIT ' . $limitPlaceholder . ' OFFSET ' . $offsetPlaceholder;
    }

    public function supportsReturning(): bool
    {
        return true;
    }

    public function supportsReturningOnModify(): bool
    {
        return true;
    }

    public function caseInsensitiveLike(string $left, string $right): string
    {
        return 'LOWER(' . $left . ') LIKE LOWER(' . $right . ')';
    }

    public function supportsNullsPlacement(): bool
    {
        return true;
    }

    private function singleAutoIncrementPrimaryKeyColumn(TableDefinition $table): ?string
    {
        if ($table->primaryKey === null || count($table->primaryKey->columns) !== 1) {
            return null;
        }

        $pkColName = $table->primaryKey->columns[0];
        $column = $table->columns[$pkColName] ?? null;

        if ($column === null || !$column->autoIncrement) {
            return null;
        }

        return $pkColName;
    }
}
