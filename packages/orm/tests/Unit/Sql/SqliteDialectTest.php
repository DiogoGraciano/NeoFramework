<?php

declare(strict_types=1);

namespace Tests\Unit\Sql;

use Diogodg\Neoorm\DatabaseConfig;
use Diogodg\Neoorm\Dialect\DialectFactory;
use Diogodg\Neoorm\Dialect\SqliteDialect;
use Diogodg\Neoorm\Migrations\DatabaseAdmin;
use Diogodg\Neoorm\Migrations\Diff\SchemaDiffer;
use Diogodg\Neoorm\Migrations\Introspection\Introspector;
use Diogodg\Neoorm\Migrations\SchemaApplier;
use Diogodg\Neoorm\Migrations\Snapshot\Snapshot;
use Diogodg\Neoorm\Migrations\Runner\PdoExecutor;
use Diogodg\Neoorm\Query\Database;
use Diogodg\Neoorm\Query\Tx;
use function Diogodg\Neoorm\Query\asc;
use function Diogodg\Neoorm\Query\eq;
use function Diogodg\Neoorm\Query\ilike;
use Diogodg\Neoorm\Schema\CheckConstraintDefinition;
use Diogodg\Neoorm\Schema\ColumnDefinition;
use Diogodg\Neoorm\Schema\ForeignKeyDefinition;
use Diogodg\Neoorm\Schema\IndexDefinition;
use Diogodg\Neoorm\Schema\Naming\ConstraintNamer;
use Diogodg\Neoorm\Schema\PrimaryKeyDefinition;
use Diogodg\Neoorm\Schema\SchemaDefinition;
use Diogodg\Neoorm\Schema\TableDefinition;
use Diogodg\Neoorm\Schema\Type\TypeSpec;
use Diogodg\Neoorm\Schema\UniqueConstraintDefinition;
use Diogodg\Neoorm\Schema\Value\DefaultValue;
use Diogodg\Neoorm\Schema\Value\ReferentialAction;
use Tests\Generated\Inserts\CountryInsert;
use Tests\Generated\Tables;
use Tests\Support\UnitTestCase;

final class SqliteDialectTest extends UnitTestCase
{
    public function testSchemaApplyAndIntrospectRoundTripHasZeroDrift(): void
    {
        $config = new DatabaseConfig('sqlite', '', '', ':memory:', '', '');
        $pdo = $config->connect();
        $dialect = DialectFactory::sqlite();

        foreach ($dialect->sessionSetup() as $stmt) {
            $pdo->exec($stmt);
        }

        $declared = new SchemaDefinition([
            new TableDefinition(
                name: 'categories',
                columns: [
                    new ColumnDefinition('id', TypeSpec::parse('INT'), notNull: true, autoIncrement: true),
                    new ColumnDefinition('slug', TypeSpec::parse('VARCHAR', 60), notNull: true),
                    new ColumnDefinition('active', TypeSpec::parse('BOOLEAN'), notNull: true, default: DefaultValue::literal(true)),
                ],
                primaryKey: new PrimaryKeyDefinition(ConstraintNamer::primaryKey('categories'), ['id']),
                uniqueConstraints: [
                    new UniqueConstraintDefinition(ConstraintNamer::unique('categories', ['slug']), ['slug']),
                ],
            ),
            new TableDefinition(
                name: 'products',
                columns: [
                    new ColumnDefinition('id', TypeSpec::parse('INT'), notNull: true, autoIncrement: true),
                    new ColumnDefinition('category_id', TypeSpec::parse('INT'), notNull: true),
                    new ColumnDefinition('name', TypeSpec::parse('VARCHAR', 120), notNull: true),
                    new ColumnDefinition('price', TypeSpec::parse('DECIMAL', '10,2'), notNull: true, default: DefaultValue::literal(0)),
                    new ColumnDefinition('created_at', TypeSpec::parse('TIMESTAMP'), notNull: true, default: DefaultValue::expression('CURRENT_TIMESTAMP')),
                ],
                primaryKey: new PrimaryKeyDefinition(ConstraintNamer::primaryKey('products'), ['id']),
                indexes: [
                    new IndexDefinition(ConstraintNamer::index('products', ['category_id']), ['category_id']),
                ],
                foreignKeys: [
                    new ForeignKeyDefinition(
                        ConstraintNamer::foreignKey('products', ['category_id'], 'categories', ['id']),
                        ['category_id'],
                        'categories',
                        ['id'],
                        onDelete: ReferentialAction::Cascade,
                    ),
                ],
                checks: [
                    new CheckConstraintDefinition(ConstraintNamer::check('products', 'price >= 0'), 'price >= 0'),
                ],
            ),
        ]);

        $normalized = $dialect->normalizeForStorage($declared);
        $ops = (new SchemaDiffer())->diff(Snapshot::baseline('sqlite'), Snapshot::initial('sqlite', $normalized));

        (new SchemaApplier($dialect, new PdoExecutor($pdo)))->apply($ops);

        $introspected = (new Introspector($pdo, $config))->introspect();
        $drift = (new SchemaDiffer())->diff($introspected, Snapshot::initial('sqlite', $normalized));

        $this->assertTrue($drift->isEmpty(), 'Expected zero drift on SQLite round-trip, got: ' . implode('; ', $drift->describe()));

        // Verify full Query layer (INSERT RETURNING, SELECT ILIKE, LIMIT/OFFSET, UPDATE RETURNING, DELETE RETURNING, nested savepoint tx)
        $pdo->exec('CREATE TABLE "country" ("id" INTEGER PRIMARY KEY AUTOINCREMENT, "name" VARCHAR(100) NOT NULL, "abbreviation" CHAR(2) NOT NULL)');

        $db = new Database($pdo, $dialect);
        $country = Tables::country();

        $br = $db->insert($country)->values(new CountryInsert('Brazil', 'BR'))->returningOne();
        $this->assertSame(1, $br->id);
        $this->assertSame('Brazil', $br->name);
        $this->assertSame('BR', $br->abbreviation);

        $found = $db->select()
            ->from($country)
            ->where(ilike($country->name, '%braz%'))
            ->limit(10)
            ->offset(0)
            ->all();
        $this->assertCount(1, $found);
        $this->assertSame('Brazil', $found[0]->name);

        $updated = $db->update($country)
            ->set(['name' => 'Brasil'])
            ->where(eq($country->id, 1))
            ->returning();
        $this->assertCount(1, $updated);
        $this->assertSame('Brasil', $updated[0]->name);

        // Nested savepoint rollback leaves outer transaction intact
        $db->transaction(function (Tx $tx) use ($country): void {
            $tx->insert($country)->values(new CountryInsert('Argentina', 'AR'))->execute();
            try {
                $tx->transaction(function (Tx $inner) use ($country): void {
                    $inner->insert($country)->values(new CountryInsert('RolledBack', 'RB'))->execute();
                    throw new \RuntimeException('abort inner');
                });
            } catch (\RuntimeException) {
            }
        });

        $codes = array_map(
            static fn ($row): string => $row->abbreviation,
            $db->select()->from($country)->orderBy(asc($country->id))->all(),
        );
        $this->assertSame(['BR', 'AR'], $codes);

        $deleted = $db->delete($country)->where(eq($country->abbreviation, 'AR'))->returning();
        $this->assertCount(1, $deleted);
        $this->assertSame('AR', $deleted[0]->abbreviation);
    }

    public function testDatabaseAdminCreatesAndRecreatesSqliteFile(): void
    {
        $path = sys_get_temp_dir() . '/neoorm_sqlite_admin_' . bin2hex(random_bytes(5)) . '.sqlite';
        try {
            $config = new DatabaseConfig('sqlite', '', '', $path, '', '');
            $admin = new DatabaseAdmin($config);

            $this->assertFalse($admin->exists());
            $admin->createIfMissing();
            $this->assertTrue($admin->exists());

            $pdo = $config->connect();
            $pdo->exec('CREATE TABLE sample (id INTEGER PRIMARY KEY)');
            $pdo = null;

            $admin->recreate();
            $this->assertTrue($admin->exists());

            $fresh = $config->connect();
            $tables = $fresh->query("SELECT name FROM sqlite_master WHERE type = 'table'")->fetchAll();
            $this->assertSame([], $tables);
        } finally {
            @unlink($path);
            @unlink($path . '-wal');
            @unlink($path . '-shm');
        }
    }

    public function testSqliteDialectMetadataAndCapabilities(): void
    {
        $dialect = new SqliteDialect();
        $this->assertSame('sqlite', $dialect->name());
        $this->assertTrue($dialect->supportsTransactionalDdl());
        $this->assertTrue($dialect->supportsReturning());
        $this->assertTrue($dialect->supportsReturningOnModify());
        $this->assertTrue($dialect->supportsNullsPlacement());
        $this->assertSame('LIMIT -1 OFFSET :p0', $dialect->limitOffsetClause(null, ':p0'));
    }
}
