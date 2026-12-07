<?php

declare(strict_types=1);

namespace Tests\Unit\Runner;

use Diogodg\Neoorm\DatabaseConfig;
use Diogodg\Neoorm\Dialect\DialectFactory;
use Diogodg\Neoorm\Migrations\Command\Down;
use Diogodg\Neoorm\Migrations\Command\Generate;
use Diogodg\Neoorm\Migrations\Command\MigrationContext;
use Diogodg\Neoorm\Migrations\Command\Up;
use Diogodg\Neoorm\Migrations\Diff\MapRenameResolver;
use Diogodg\Neoorm\Migrations\Exception\MigrationException;
use Diogodg\Neoorm\Migrations\Introspection\Introspector;
use Diogodg\Neoorm\Migrations\Runner\MigrationRunner;
use Diogodg\Neoorm\Migrations\Runner\PdoExecutor;
use Diogodg\Neoorm\Migrations\Runner\PdoMigrationRepository;
use Diogodg\Neoorm\Migrations\Runner\PdoTransactions;
use Diogodg\Neoorm\Migrations\Snapshot\MigrationDirectory;
use Diogodg\Neoorm\Schema\ColumnDefinition;
use Diogodg\Neoorm\Schema\ModelSchemaLoader;
use Diogodg\Neoorm\Schema\Naming\ConstraintNamer;
use Diogodg\Neoorm\Schema\PrimaryKeyDefinition;
use Diogodg\Neoorm\Schema\SchemaDefinition;
use Diogodg\Neoorm\Schema\TableDefinition;
use Diogodg\Neoorm\Schema\Type\TypeSpec;
use Tests\Support\UnitTestCase;

final class MigrationDownTest extends UnitTestCase
{
    private string $dir;

    protected function setUp(): void
    {
        parent::setUp();
        $this->dir = sys_get_temp_dir() . '/neoorm_down_' . bin2hex(random_bytes(6));
        mkdir($this->dir . '/Models', 0777, true);
        mkdir($this->dir . '/Migrations', 0777, true);
    }

    protected function tearDown(): void
    {
        $this->deleteTree($this->dir);
        parent::tearDown();
    }

    public function testMigrationDownRevertsStepsUsingSnapshotsAndReappliesCleanly(): void
    {
        $dbPath = $this->dir . '/test.sqlite';
        $config = new DatabaseConfig('sqlite', '', '', $dbPath, '', '');
        $dialect = DialectFactory::sqlite();
        $migrationsDir = new MigrationDirectory($this->dir . '/Migrations', 'sqlite');

        // Migration 0: create table users
        $s0 = new SchemaDefinition([
            new TableDefinition(
                name: 'users',
                columns: [
                    new ColumnDefinition('id', TypeSpec::parse('INT'), notNull: true, autoIncrement: true),
                    new ColumnDefinition('name', TypeSpec::parse('VARCHAR', 100), notNull: true),
                ],
                primaryKey: new PrimaryKeyDefinition(ConstraintNamer::primaryKey('users'), ['id']),
            ),
        ]);
        $this->writeMigration($migrationsDir, $dialect, 0, 'create_users', $s0, null);

        // Migration 1: add column email
        $s1 = new SchemaDefinition([
            new TableDefinition(
                name: 'users',
                columns: [
                    new ColumnDefinition('id', TypeSpec::parse('INT'), notNull: true, autoIncrement: true),
                    new ColumnDefinition('name', TypeSpec::parse('VARCHAR', 100), notNull: true),
                    new ColumnDefinition('email', TypeSpec::parse('VARCHAR', 180)),
                ],
                primaryKey: new PrimaryKeyDefinition(ConstraintNamer::primaryKey('users'), ['id']),
            ),
        ]);
        $this->writeMigration($migrationsDir, $dialect, 1, 'add_email', $s1, $s0);

        // Migration 2: rename column name -> full_name
        $s2 = new SchemaDefinition([
            new TableDefinition(
                name: 'users',
                columns: [
                    new ColumnDefinition('id', TypeSpec::parse('INT'), notNull: true, autoIncrement: true),
                    new ColumnDefinition('full_name', TypeSpec::parse('VARCHAR', 100), notNull: true),
                    new ColumnDefinition('email', TypeSpec::parse('VARCHAR', 180)),
                ],
                primaryKey: new PrimaryKeyDefinition(ConstraintNamer::primaryKey('users'), ['id']),
            ),
        ]);
        $this->writeMigration(
            $migrationsDir,
            $dialect,
            2,
            'rename_name',
            $s2,
            $s1,
            new MapRenameResolver(['users.name:full_name']),
            writeDownFile: true,
        );

        // .down.sql must NOT show up as an orphan migration file
        $pdo = $config->connect();
        $runner = new MigrationRunner(
            $dialect,
            $migrationsDir,
            new PdoMigrationRepository($pdo, $dialect, '_neoorm_migrations'),
            new PdoExecutor($pdo),
            new PdoTransactions($pdo),
        );

        $this->assertSame([], $runner->status()->orphanFiles);

        // Apply all 3 migrations
        $up = $runner->up();
        $this->assertSame(['create_users', 'add_email', 'rename_name'], $up->tags());

        $introspector = new Introspector($pdo, $config);
        $this->assertTrue($introspector->introspect(['users'])->table('users')?->hasColumn('full_name') ?? false);

        // Dry-run down 1 step leaves DB untouched
        $dry = $runner->down(step: 1, dryRun: true);
        $this->assertTrue($dry->dryRun);
        $this->assertSame(['rename_name'], $dry->tags());
        $this->assertSame('down.sql', $dry->reverted[0]->source);
        $this->assertTrue($introspector->introspect(['users'])->table('users')?->hasColumn('full_name') ?? false);

        // Revert 1 step (uses explicit .down.sql -> renames full_name back to name)
        $down1 = $runner->down(step: 1);
        $this->assertSame(['rename_name'], $down1->tags());
        $this->assertSame(['create_users', 'add_email'], $down1->remaining);
        $this->assertTrue($introspector->introspect(['users'])->table('users')?->hasColumn('name') ?? false);
        $this->assertFalse($introspector->introspect(['users'])->table('users')?->hasColumn('full_name') ?? true);

        // Revert down to create_users (uses snapshot reverse diff -> drops email)
        $down2 = $runner->down(to: 'create_users');
        $this->assertSame(['add_email'], $down2->tags());
        $this->assertSame('snapshot', $down2->reverted[0]->source);
        $this->assertSame(['create_users'], $down2->remaining);
        $this->assertFalse($introspector->introspect(['users'])->table('users')?->hasColumn('email') ?? true);

        // Revert down to base (drops users table)
        $downBase = $runner->down(to: 'base');
        $this->assertSame(['create_users'], $downBase->tags());
        $this->assertSame([], $downBase->remaining);
        $this->assertNotContains('users', $introspector->tableNames());

        // Re-applying up brings all 3 migrations back cleanly
        $reup = $runner->up();
        $this->assertSame(['create_users', 'add_email', 'rename_name'], $reup->tags());
        $this->assertTrue($introspector->introspect(['users'])->table('users')?->hasColumn('full_name') ?? false);
    }

    public function testMigrationDownRejectsInvalidStepAndUnknownTarget(): void
    {
        $config = new DatabaseConfig('sqlite', '', '', ':memory:', '', '');
        $pdo = $config->connect();
        $dialect = DialectFactory::sqlite();
        $migrationsDir = new MigrationDirectory($this->dir . '/Migrations', 'sqlite');

        $s0 = new SchemaDefinition([
            new TableDefinition(
                name: 'notes',
                columns: [new ColumnDefinition('id', TypeSpec::parse('INT'), notNull: true, autoIncrement: true)],
                primaryKey: new PrimaryKeyDefinition(ConstraintNamer::primaryKey('notes'), ['id']),
            ),
        ]);
        $this->writeMigration($migrationsDir, $dialect, 0, 'create_notes', $s0, null);

        $runner = new MigrationRunner(
            $dialect,
            $migrationsDir,
            new PdoMigrationRepository($pdo, $dialect, '_neoorm_migrations'),
            new PdoExecutor($pdo),
            new PdoTransactions($pdo),
        );
        $runner->up();

        try {
            $runner->down(step: 0);
            $this->fail('Expected --step 0 to fail.');
        } catch (MigrationException) {
            $this->addToAssertionCount(1);
        }

        $this->expectException(MigrationException::class);
        $runner->down(to: 'non_existent_tag');
    }

    private function writeMigration(
        MigrationDirectory $dir,
        \Diogodg\Neoorm\Dialect\Dialect $dialect,
        int $index,
        string $tag,
        SchemaDefinition $schema,
        ?SchemaDefinition $previous,
        ?\Diogodg\Neoorm\Migrations\Diff\RenameResolver $renames = null,
        bool $writeDownFile = false,
    ): void {
        $prevSnap = $previous === null
            ? \Diogodg\Neoorm\Migrations\Snapshot\Snapshot::baseline($dialect->name())
            : $dir->readSnapshot($index - 1);
        $targetSnap = $index === 0
            ? \Diogodg\Neoorm\Migrations\Snapshot\Snapshot::initial($dialect->name(), $schema)
            : $prevSnap->next($schema);

        $ops = (new \Diogodg\Neoorm\Migrations\Diff\SchemaDiffer($renames ?? new \Diogodg\Neoorm\Migrations\Diff\NoRenameResolver()))
            ->diff($prevSnap, $targetSnap);

        $tables = [];
        $columns = [];
        foreach ($ops as $op) {
            if ($op instanceof \Diogodg\Neoorm\Migrations\Operation\RenameTable) {
                $tables[$op->from] = $op->to;
            }
            if ($op instanceof \Diogodg\Neoorm\Migrations\Operation\RenameColumn) {
                $columns[$op->table . '.' . $op->from] = $op->to;
            }
        }
        $finalSnap = $targetSnap->withMeta(new \Diogodg\Neoorm\Migrations\Snapshot\SnapshotMeta($tables, $columns));
        $sql = (new \Diogodg\Neoorm\Dialect\SqlWriter())->write($dialect->compileAll($ops));
        $dir->write($index, $tag, $sql, $finalSnap);

        if ($writeDownFile) {
            $downOps = (new \Diogodg\Neoorm\Migrations\Diff\SchemaDiffer(Generate::reverseRenames($finalSnap->meta)))
                ->diff($finalSnap, $prevSnap);
            $downSql = (new \Diogodg\Neoorm\Dialect\SqlWriter())->write($dialect->compileAll($downOps));
            $dir->writeDownSql($index, $tag, $downSql);
        }
    }

    private function deleteTree(string $path): void
    {
        if (!is_dir($path)) {
            return;
        }
        foreach (scandir($path) ?: [] as $entry) {
            if ($entry === '.' || $entry === '..') {
                continue;
            }
            $full = $path . DIRECTORY_SEPARATOR . $entry;
            is_dir($full) ? $this->deleteTree($full) : @unlink($full);
        }
        @rmdir($path);
    }
}
