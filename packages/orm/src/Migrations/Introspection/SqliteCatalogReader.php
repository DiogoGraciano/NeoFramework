<?php

declare(strict_types=1);

namespace Diogodg\Neoorm\Migrations\Introspection;

use Diogodg\Neoorm\Schema\CheckConstraintDefinition;
use Diogodg\Neoorm\Schema\ColumnDefinition;
use Diogodg\Neoorm\Schema\ForeignKeyDefinition;
use Diogodg\Neoorm\Schema\IndexDefinition;
use Diogodg\Neoorm\Schema\Naming\ConstraintNamer;
use Diogodg\Neoorm\Schema\PrimaryKeyDefinition;
use Diogodg\Neoorm\Schema\SchemaDefinition;
use Diogodg\Neoorm\Schema\TableDefinition;
use Diogodg\Neoorm\Schema\TableOptions;
use Diogodg\Neoorm\Schema\UniqueConstraintDefinition;
use Diogodg\Neoorm\Schema\Value\ReferentialAction;
use PDO;

/**
 * Lê o catálogo de um banco SQLite 3 via `sqlite_master` e `PRAGMA`s.
 */
final class SqliteCatalogReader implements CatalogReader
{
    public function __construct(private readonly PDO $pdo)
    {
    }

    public function tableNames(): array
    {
        $rows = $this->query(
            "SELECT name FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
        );

        return array_map(static fn (array $row): string => (string) $row['name'], $rows);
    }

    public function read(?array $onlyTables = null): SchemaDefinition
    {
        $wanted = $onlyTables === null ? null : array_fill_keys(array_map('strtolower', $onlyTables), true);
        $tables = [];

        foreach ($this->tableSqlMap() as $name => $createSql) {
            if ($wanted !== null && !isset($wanted[strtolower($name)])) {
                continue;
            }

            $columnRows = $this->query('PRAGMA table_info(' . $this->quoteIdentifier($name) . ')');
            if ($columnRows === []) {
                continue;
            }

            $hasAutoIncrement = $this->hasAutoIncrement($createSql);
            $pkColumnsByPos = [];
            foreach ($columnRows as $row) {
                $pkPos = (int) ($row['pk'] ?? 0);
                if ($pkPos > 0) {
                    $pkColumnsByPos[$pkPos] = (string) $row['name'];
                }
            }
            ksort($pkColumnsByPos);
            $pkColumns = array_values($pkColumnsByPos);

            $columns = [];
            foreach ($columnRows as $row) {
                $colName = (string) $row['name'];
                $type = SqliteNormalizer::type((string) ($row['type'] ?? ''));
                $isSingleIntPk = count($pkColumns) === 1 && $pkColumns[0] === $colName;
                $autoIncrement = $isSingleIntPk && $hasAutoIncrement;
                $notNull = ((int) ($row['notnull'] ?? 0)) === 1 || $isSingleIntPk;
                $default = $autoIncrement
                    ? \Diogodg\Neoorm\Schema\Value\DefaultValue::none()
                    : SqliteNormalizer::default($row['dflt_value'] !== null ? (string) $row['dflt_value'] : null, $type);

                $columns[] = new ColumnDefinition(
                    name: $colName,
                    type: $type,
                    notNull: $notNull,
                    default: $default,
                    autoIncrement: $autoIncrement,
                );
            }

            $primaryKey = $pkColumns === []
                ? null
                : new PrimaryKeyDefinition(
                    $this->extractPrimaryKeyName($createSql) ?? ConstraintNamer::primaryKey($name),
                    $pkColumns,
                );

            [$uniques, $indexes] = $this->indexesAndUniquesOf($name);
            $foreignKeys = $this->foreignKeysOf($name, $createSql);
            $checks = $this->checksOf($createSql);

            $tables[] = new TableDefinition(
                name: $name,
                columns: $columns,
                primaryKey: $primaryKey,
                uniqueConstraints: $uniques,
                indexes: $indexes,
                foreignKeys: $foreignKeys,
                checks: $checks,
                comment: null,
                options: new TableOptions(),
            );
        }

        return new SchemaDefinition($tables);
    }

    /**
     * @return array<string,string>
     */
    private function tableSqlMap(): array
    {
        $rows = $this->query(
            "SELECT name, sql FROM sqlite_master WHERE type = 'table' AND name NOT LIKE 'sqlite_%' ORDER BY name",
        );

        $map = [];
        foreach ($rows as $row) {
            $map[(string) $row['name']] = (string) ($row['sql'] ?? '');
        }

        return $map;
    }

    /**
     * @return array{0:list<UniqueConstraintDefinition>, 1:list<IndexDefinition>}
     */
    private function indexesAndUniquesOf(string $table): array
    {
        $rows = $this->query('PRAGMA index_list(' . $this->quoteIdentifier($table) . ')');

        $uniques = [];
        $indexes = [];

        foreach ($rows as $row) {
            $origin = (string) ($row['origin'] ?? 'c');
            if ($origin === 'pk') {
                continue;
            }

            $indexName = (string) $row['name'];
            $isUnique = ((int) ($row['unique'] ?? 0)) === 1;
            $infoRows = $this->query('PRAGMA index_info(' . $this->quoteIdentifier($indexName) . ')');

            usort($infoRows, static fn (array $a, array $b): int => ((int) $a['seqno']) <=> ((int) $b['seqno']));

            $cols = [];
            foreach ($infoRows as $info) {
                if (isset($info['name']) && is_string($info['name']) && $info['name'] !== '') {
                    $cols[] = $info['name'];
                }
            }

            if ($cols === []) {
                continue;
            }

            if ($origin === 'u' || ($isUnique && str_ends_with($indexName, '_unique'))) {
                $name = str_starts_with($indexName, 'sqlite_autoindex_')
                    ? ConstraintNamer::unique($table, $cols)
                    : $indexName;
                $uniques[] = new UniqueConstraintDefinition($name, $cols);
            } else {
                $indexes[] = new IndexDefinition($indexName, $cols, unique: $isUnique);
            }
        }

        return [$uniques, $indexes];
    }

    /**
     * @return list<ForeignKeyDefinition>
     */
    private function foreignKeysOf(string $table, string $createSql): array
    {
        $rows = $this->query('PRAGMA foreign_key_list(' . $this->quoteIdentifier($table) . ')');
        if ($rows === []) {
            return [];
        }

        $namedFks = $this->extractNamedForeignKeys($createSql);

        /** @var array<int,list<array<string,mixed>>> $grouped */
        $grouped = [];
        foreach ($rows as $row) {
            $grouped[(int) $row['id']][] = $row;
        }

        $foreignKeys = [];
        foreach ($grouped as $entries) {
            usort($entries, static fn (array $a, array $b): int => ((int) $a['seq']) <=> ((int) $b['seq']));

            $first = $entries[0];
            $refTable = (string) $first['table'];
            $cols = [];
            $refCols = [];

            foreach ($entries as $entry) {
                $cols[] = (string) $entry['from'];
                $refCols[] = (string) ($entry['to'] ?? '');
            }

            $sig = strtolower(implode(',', $cols) . '->' . $refTable . '(' . implode(',', $refCols) . ')');
            $fkName = $namedFks[$sig] ?? ConstraintNamer::foreignKey($table, $cols, $refTable, $refCols);

            $foreignKeys[] = new ForeignKeyDefinition(
                name: $fkName,
                columns: $cols,
                referencedTable: $refTable,
                referencedColumns: $refCols,
                onDelete: ReferentialAction::canonical((string) ($first['on_delete'] ?? 'NO ACTION')),
                onUpdate: ReferentialAction::canonical((string) ($first['on_update'] ?? 'NO ACTION')),
            );
        }

        return $foreignKeys;
    }

    /**
     * @return list<CheckConstraintDefinition>
     */
    private function checksOf(string $createSql): array
    {
        $checks = [];
        if (preg_match_all('/CONSTRAINT\s+"([^"]+)"\s+CHECK\s*\(/i', $createSql, $matches, PREG_OFFSET_CAPTURE)) {
            foreach ($matches[1] as $i => [$name, $_]) {
                $openParenPos = (int) $matches[0][$i][1] + strlen($matches[0][$i][0]) - 1;
                $expr = self::extractBalancedParentheses($createSql, $openParenPos);
                if ($expr !== null && trim($expr) !== '') {
                    $checks[] = new CheckConstraintDefinition($name, trim($expr));
                }
            }
        }

        return $checks;
    }

    private function hasAutoIncrement(string $createSql): bool
    {
        return preg_match('/\bPRIMARY\s+KEY\s+AUTOINCREMENT\b/i', $createSql) === 1;
    }

    private function extractPrimaryKeyName(string $createSql): ?string
    {
        if (preg_match('/CONSTRAINT\s+"([^"]+)"\s+PRIMARY\s+KEY\s*\(/i', $createSql, $match) === 1) {
            return $match[1];
        }

        return null;
    }

    /**
     * @return array<string,string>
     */
    private function extractNamedForeignKeys(string $createSql): array
    {
        $map = [];
        $pattern = '/CONSTRAINT\s+"([^"]+)"\s+FOREIGN\s+KEY\s*\(([^)]+)\)\s+REFERENCES\s+"([^"]+)"\s*\(([^)]+)\)/i';
        if (preg_match_all($pattern, $createSql, $matches, PREG_SET_ORDER)) {
            foreach ($matches as $m) {
                $cols = array_map(static fn (string $c): string => trim($c, " \t\n\r\"`"), explode(',', $m[2]));
                $refCols = array_map(static fn (string $c): string => trim($c, " \t\n\r\"`"), explode(',', $m[4]));
                $sig = strtolower(implode(',', $cols) . '->' . $m[3] . '(' . implode(',', $refCols) . ')');
                $map[$sig] = $m[1];
            }
        }

        return $map;
    }

    private static function extractBalancedParentheses(string $sql, int $openPos): ?string
    {
        $len = strlen($sql);
        $depth = 0;
        $inQuote = false;

        for ($i = $openPos; $i < $len; $i++) {
            $ch = $sql[$i];
            if ($inQuote) {
                if ($ch === "'") {
                    if ($i + 1 < $len && $sql[$i + 1] === "'") {
                        $i++;
                        continue;
                    }
                    $inQuote = false;
                }
                continue;
            }
            if ($ch === "'") {
                $inQuote = true;
                continue;
            }
            if ($ch === '(') {
                $depth++;
            } elseif ($ch === ')') {
                $depth--;
                if ($depth === 0) {
                    return substr($sql, $openPos + 1, $i - $openPos - 1);
                }
            }
        }

        return null;
    }

    private function quoteIdentifier(string $identifier): string
    {
        return '"' . str_replace('"', '""', $identifier) . '"';
    }

    /**
     * @return list<array<string,mixed>>
     */
    private function query(string $sql): array
    {
        $stmt = $this->pdo->query($sql);
        if ($stmt === false) {
            return [];
        }

        /** @var list<array<string,mixed>> */
        return $stmt->fetchAll(PDO::FETCH_ASSOC);
    }
}
