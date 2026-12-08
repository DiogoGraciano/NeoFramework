<?php
declare(strict_types=1);

namespace NeoFramework\Features\Tests;

use InvalidArgumentException;
use NeoFramework\Features\FeatureStoreInterface;
use NeoFramework\Features\FeatureValue;
use NeoFramework\Features\Stores\CacheFeatureStore;
use NeoFramework\Features\Stores\InMemoryFeatureStore;
use NeoFramework\Features\Stores\PdoFeatureStore;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Cache\Adapter\ArrayAdapter;

final class FeatureStoresTest extends TestCase
{
    #[DataProvider('storeProvider')]
    public function testStoreContractCrudAndPurge(FeatureStoreInterface $store): void
    {
        self::assertNull($store->get('missing', '__global__'));

        $store->set('billing/v2', 'identity:user@example.com', true);
        $store->set('theme', 'identity:user@example.com', 'solar');
        $store->set('limits', 'identity:user@example.com', ['max' => 50, 'tags' => ['a', 'b']]);
        $store->set('legacy', 'identity:user@example.com', false);
        $store->set('billing/v2', '__global__', false);

        $billing = $store->get('billing/v2', 'identity:user@example.com');
        self::assertInstanceOf(FeatureValue::class, $billing);
        self::assertTrue($billing->active);
        self::assertTrue($billing->value);

        $theme = $store->get('theme', 'identity:user@example.com');
        self::assertInstanceOf(FeatureValue::class, $theme);
        self::assertTrue($theme->active);
        self::assertSame('solar', $theme->value);

        $limits = $store->get('limits', 'identity:user@example.com');
        self::assertInstanceOf(FeatureValue::class, $limits);
        self::assertTrue($limits->active);
        self::assertSame(['max' => 50, 'tags' => ['a', 'b']], $limits->value);

        $legacy = $store->get('legacy', 'identity:user@example.com');
        self::assertInstanceOf(FeatureValue::class, $legacy);
        self::assertFalse($legacy->active);
        self::assertFalse($legacy->value);

        // Overwrite existing entry (upsert).
        $store->set('theme', 'identity:user@example.com', 'midnight');
        self::assertSame('midnight', $store->get('theme', 'identity:user@example.com')?->value);

        self::assertSame([
            'billing/v2' => true,
            'legacy' => false,
            'limits' => ['max' => 50, 'tags' => ['a', 'b']],
            'theme' => 'midnight',
        ], $store->allForScope('identity:user@example.com'));

        $store->delete('legacy', 'identity:user@example.com');
        self::assertNull($store->get('legacy', 'identity:user@example.com'));

        $store->purge('billing/v2');
        self::assertNull($store->get('billing/v2', 'identity:user@example.com'));
        self::assertNull($store->get('billing/v2', '__global__'));
        self::assertSame('midnight', $store->get('theme', 'identity:user@example.com')?->value);

        $store->purge();
        self::assertSame([], $store->allForScope('identity:user@example.com'));
    }

    /** @return array<string,array{0:FeatureStoreInterface}> */
    public static function storeProvider(): array
    {
        $sqlite = new PDO('sqlite::memory:');
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $pdoStore = new PdoFeatureStore($sqlite);
        $pdoStore->ensureSchema();

        return [
            'in-memory' => [new InMemoryFeatureStore()],
            'psr6-cache' => [new CacheFeatureStore(new ArrayAdapter())],
            'pdo-sqlite' => [$pdoStore],
        ];
    }

    public function testCacheFeatureStorePurgeDoesNotEvictUnrelatedPoolEntries(): void
    {
        $pool = new ArrayAdapter();
        $unrelated = $pool->getItem('app_unrelated_key');
        $unrelated->set('keep-me');
        $pool->save($unrelated);

        $store = new CacheFeatureStore($pool);
        $store->set('flag:a', 'identity:1', true);
        $store->purge();

        self::assertNull($store->get('flag:a', 'identity:1'));
        self::assertTrue($pool->getItem('app_unrelated_key')->isHit());
        self::assertSame('keep-me', $pool->getItem('app_unrelated_key')->get());
    }

    public function testPdoEnsureSchemaIsIdempotentAndBuildsPortableDdl(): void
    {
        $sqlite = new PDO('sqlite::memory:');
        $sqlite->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $store = new PdoFeatureStore($sqlite);
        $store->ensureSchema();
        $store->ensureSchema();

        $store->set('nullable', '__global__', null);
        $value = $store->get('nullable', '__global__');
        self::assertInstanceOf(FeatureValue::class, $value);
        self::assertFalse($value->active);
        self::assertNull($value->value);

        $mysqlDdl = PdoFeatureStore::schemaStatements('mysql');
        self::assertCount(1, $mysqlDdl);
        self::assertStringContainsString('`neo_feature_flags`', $mysqlDdl[0]);
        self::assertStringContainsString('value JSON NOT NULL', $mysqlDdl[0]);
        self::assertStringContainsString('PRIMARY KEY (feature, scope_key)', $mysqlDdl[0]);

        $pgsqlDdl = PdoFeatureStore::schemaStatements('pgsql');
        self::assertCount(2, $pgsqlDdl);
        self::assertStringContainsString('"neo_feature_flags"', $pgsqlDdl[0]);
        self::assertStringContainsString('value JSONB NOT NULL', $pgsqlDdl[0]);
        self::assertStringContainsString('PRIMARY KEY (feature, scope_key)', $pgsqlDdl[0]);
    }

    public function testPdoFeatureStoreRejectsInvalidTableName(): void
    {
        $sqlite = new PDO('sqlite::memory:');

        $this->expectException(InvalidArgumentException::class);
        new PdoFeatureStore($sqlite, 'invalid-table;drop');
    }

    public function testCacheFeatureStoreRejectsInvalidPrefix(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new CacheFeatureStore(new ArrayAdapter(), 'bad:prefix');
    }
}
