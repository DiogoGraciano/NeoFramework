<?php
declare(strict_types=1);

namespace NeoFramework\Inspector\Tests;

use InvalidArgumentException;
use NeoFramework\Inspector\EntryStoreInterface;
use NeoFramework\Inspector\EntryType;
use NeoFramework\Inspector\InspectorEntry;
use NeoFramework\Inspector\Stores\FileEntryStore;
use NeoFramework\Inspector\Stores\InMemoryEntryStore;
use NeoFramework\Inspector\Stores\PdoEntryStore;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class EntryStoresTest extends TestCase
{
    /** @var list<string> */
    private array $tempPaths = [];

    protected function tearDown(): void
    {
        foreach ($this->tempPaths as $path) {
            $this->removePath($path);
        }
        $this->tempPaths = [];
    }

    /**
     * @return array<string,array{0:EntryStoreInterface}>
     */
    public static function storeProvider(): array
    {
        $sqlite = new PDO('sqlite::memory:');
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdoStore = new PdoEntryStore($sqlite);
        $pdoStore->ensureSchema();

        $tempDir = sys_get_temp_dir() . '/neo_inspector_provider_' . bin2hex(random_bytes(6));

        return [
            'in-memory' => [new InMemoryEntryStore()],
            'file-jsonl' => [new FileEntryStore($tempDir . '/entries.jsonl')],
            'pdo-sqlite' => [$pdoStore],
        ];
    }

    #[DataProvider('storeProvider')]
    public function testStoreContractRecordFindRecentByBatchPruneAndClear(EntryStoreInterface $store): void
    {
        if ($store instanceof FileEntryStore) {
            $this->tempPaths[] = dirname($store->path());
        }

        self::assertNull($store->find('missing'));
        self::assertSame([], $store->recent());

        $e1 = new InspectorEntry('id-1', 'batch-a', EntryType::Request, 'GET /old', 10.0, '200', ['k' => 'v1'], ['http'], 1000.0);
        $e2 = new InspectorEntry('id-2', 'batch-a', EntryType::Query, 'SELECT 1', 120.0, 'ok', ['sql' => 'SELECT 1'], ['query', 'slow'], 1001.0);
        $e3 = new InspectorEntry('id-3', 'batch-b', EntryType::Query, 'SELECT 2', 5.0, 'ok', ['sql' => 'SELECT 2'], ['query'], 2000.0);
        $e4 = new InspectorEntry('id-4', 'batch-a', EntryType::Cache, 'cache hit', null, 'hit', ['hit' => true], ['cache', 'hit'], 2005.0);

        foreach ([$e1, $e2, $e3, $e4] as $entry) {
            $store->record($entry);
        }

        $found = $store->find('id-2');
        self::assertNotNull($found);
        self::assertSame('batch-a', $found->batchId);
        self::assertSame(EntryType::Query, $found->type);
        self::assertSame(120.0, $found->durationMs);
        self::assertSame(['query', 'slow'], $found->tags);

        $recentAll = $store->recent(limit: 10);
        self::assertCount(4, $recentAll);
        self::assertSame(['id-4', 'id-3', 'id-2', 'id-1'], array_map(static fn (InspectorEntry $e): string => $e->id, $recentAll));

        $recentLimited = $store->recent(limit: 2);
        self::assertCount(2, $recentLimited);
        self::assertSame(['id-4', 'id-3'], array_map(static fn (InspectorEntry $e): string => $e->id, $recentLimited));

        $queries = $store->recent(type: EntryType::Query, limit: 10);
        self::assertCount(2, $queries);
        self::assertSame(['id-3', 'id-2'], array_map(static fn (InspectorEntry $e): string => $e->id, $queries));

        $slowQueries = $store->recent(type: EntryType::Query, limit: 10, tag: 'slow');
        self::assertCount(1, $slowQueries);
        self::assertSame('id-2', $slowQueries[0]->id);

        $batchA = $store->byBatch('batch-a');
        self::assertCount(3, $batchA);
        self::assertSame(['id-1', 'id-2', 'id-4'], array_map(static fn (InspectorEntry $e): string => $e->id, $batchA));

        $pruned = $store->prune(2000);
        self::assertSame(2, $pruned);
        self::assertNull($store->find('id-1'));
        self::assertNull($store->find('id-2'));
        self::assertNotNull($store->find('id-3'));
        self::assertNotNull($store->find('id-4'));

        $store->clear();
        self::assertSame([], $store->recent());
        self::assertNull($store->find('id-3'));
    }

    public function testInMemoryStoreRespectsMaxEntriesCap(): void
    {
        $store = new InMemoryEntryStore(maxEntries: 2);

        $store->record(new InspectorEntry('1', 'b', EntryType::Cache, 'c1', recordedAt: 10.0));
        $store->record(new InspectorEntry('2', 'b', EntryType::Cache, 'c2', recordedAt: 20.0));
        $store->record(new InspectorEntry('3', 'b', EntryType::Cache, 'c3', recordedAt: 30.0));

        self::assertNull($store->find('1'));
        self::assertNotNull($store->find('2'));
        self::assertNotNull($store->find('3'));
    }

    public function testFileEntryStoreWorksWithDirectoryAndPersistsJsonlAcrossInstances(): void
    {
        $dir = sys_get_temp_dir() . '/neo_inspector_dir_' . bin2hex(random_bytes(6));
        $this->tempPaths[] = $dir;

        $writer = new FileEntryStore($dir);
        $writer->record(new InspectorEntry('old-1', 'b1', EntryType::Request, 'GET /a', 10.0, '200', recordedAt: 500.0));
        $writer->record(new InspectorEntry('new-1', 'b2', EntryType::Request, 'GET /b', 20.0, '200', recordedAt: 1500.0));

        $reader = new FileEntryStore($dir);
        self::assertCount(2, $reader->recent());
        self::assertSame(1, $reader->prune(1000));

        $reloaded = new FileEntryStore($dir);
        $entries = $reloaded->recent();
        self::assertCount(1, $entries);
        self::assertSame('new-1', $entries[0]->id);
    }

    public function testPdoEntryStoreBuildsPortableSchemaWithRequiredIndexesAndValidation(): void
    {
        $sqlite = new PDO('sqlite::memory:');
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $store = new PdoEntryStore($sqlite);
        $store->ensureSchema();
        $store->ensureSchema();

        foreach (['pgsql', 'mysql', 'sqlite'] as $driver) {
            $ddl = implode("\n", PdoEntryStore::schemaStatements($driver));
            self::assertStringContainsString('neo_inspector_entries', $ddl);
            self::assertStringContainsString('batch_id', $ddl);
            self::assertStringContainsString('type', $ddl);
            self::assertStringContainsString('recorded_at', $ddl);
            self::assertStringContainsString('neo_inspector_entries_batch_id_idx', $ddl);
            self::assertStringContainsString('neo_inspector_entries_type_idx', $ddl);
            self::assertStringContainsString('neo_inspector_entries_recorded_at_idx', $ddl);
        }

        $this->expectException(InvalidArgumentException::class);
        new PdoEntryStore($sqlite, 'bad-table;drop');
    }

    private function removePath(string $path): void
    {
        if (is_file($path)) {
            @unlink($path);

            return;
        }

        if (!is_dir($path)) {
            return;
        }

        foreach (scandir($path) ?: [] as $item) {
            if ($item === '.' || $item === '..') {
                continue;
            }
            $this->removePath($path . DIRECTORY_SEPARATOR . $item);
        }

        @rmdir($path);
    }
}
