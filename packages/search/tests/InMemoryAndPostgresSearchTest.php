<?php
declare(strict_types=1);

namespace NeoFramework\Search\Tests;

use InvalidArgumentException;
use NeoFramework\Search\Engines\InMemorySearchEngine;
use NeoFramework\Search\Engines\PostgresFullTextEngine;
use NeoFramework\Search\SearchDocument;
use NeoFramework\Search\SearchQuery;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class InMemoryAndPostgresSearchTest extends TestCase
{
    public function testSearchQueryBuilderIsImmutable(): void
    {
        $base = SearchQuery::create('neo');
        $refined = $base
            ->where('status', 'published')
            ->whereIn('category', ['php', 'search'])
            ->orderBy('views', 'desc')
            ->facets(['category'])
            ->attributes(['id', 'title'])
            ->paginate(page: 3, perPage: 15);

        self::assertSame('neo', $base->query);
        self::assertSame([], $base->filters);
        self::assertSame([], $base->sort);
        self::assertSame([], $base->facets);
        self::assertSame([], $base->attributes);
        self::assertSame(1, $base->page);
        self::assertSame(20, $base->perPage);
        self::assertSame(0, $base->offset());

        self::assertSame(['status' => 'published', 'category' => ['php', 'search']], $refined->filters);
        self::assertSame(['views' => 'desc'], $refined->sort);
        self::assertSame(['category'], $refined->facets);
        self::assertSame(['id', 'title'], $refined->attributes);
        self::assertSame(3, $refined->page);
        self::assertSame(15, $refined->perPage);
        self::assertSame(30, $refined->offset());
    }

    public function testInMemorySearchRelevanceTokenizationAndCaseInsensitivity(): void
    {
        $engine = new InMemorySearchEngine();
        $engine->index('articles', [
            new SearchDocument('articles', '1', [
                'title' => 'Introdução ao PHP',
                'body' => 'Guia básico sobre sintaxe PHP.',
                'category' => 'backend',
            ]),
            new SearchDocument('articles', '2', [
                'title' => 'Search Engine no NeoFramework',
                'body' => 'Busca full-text rápida com PHP Search Engine e facetas.',
                'category' => 'search',
            ]),
            new SearchDocument('articles', '3', [
                'title' => 'Rust Systems',
                'body' => 'Programação de sistemas sem garbage collector.',
                'category' => 'systems',
            ]),
            new SearchDocument('articles', '4', [
                'title' => 'Searchable Models',
                'body' => 'Como indexar modelos.',
                'category' => 'search',
            ]),
        ]);

        $result = $engine->search('articles', SearchQuery::create('PHP SEARCH'));

        self::assertSame(3, $result->total);
        self::assertSame('2', $result->hits[0]['id']);
        self::assertContains($result->hits[1]['id'], ['1', '4']);
        self::assertNotContains('3', array_column($result->hits, 'id'));
        self::assertGreaterThanOrEqual(0.0, $result->processingTimeMs);
    }

    public function testInMemoryFiltersSortingFacetsAttributesAndPagination(): void
    {
        $engine = $this->seededInMemoryEngine();

        $query = SearchQuery::create('')
            ->where('published', true)
            ->whereIn('category', ['php', 'search'])
            ->orderBy('views', 'desc')
            ->facets(['category', 'tags'])
            ->attributes(['id', 'title', 'views'])
            ->paginate(page: 1, perPage: 2);

        $page1 = $engine->search('articles', $query);

        self::assertSame(3, $page1->total);
        self::assertSame(1, $page1->page);
        self::assertSame(2, $page1->perPage);
        self::assertSame(2, $page1->lastPage());
        self::assertCount(2, $page1->hits);
        self::assertSame(['id', 'title', 'views'], array_keys($page1->hits[0]));
        self::assertSame('3', $page1->hits[0]['id']);
        self::assertSame('1', $page1->hits[1]['id']);
        self::assertSame([
            'category' => ['php' => 2, 'search' => 1],
            'tags' => ['neo' => 3, 'fts' => 2, 'orm' => 1],
        ], $page1->facets);

        $page2 = $engine->search('articles', $query->paginate(page: 2, perPage: 2));
        self::assertSame(3, $page2->total);
        self::assertCount(1, $page2->hits);
        self::assertSame('2', $page2->hits[0]['id']);
    }

    /**
     * @param array<string, mixed> $filters
     * @param list<string> $expectedIds
     */
    #[DataProvider('provideInMemoryFilterCases')]
    public function testInMemoryFilterVariations(array $filters, array $expectedIds): void
    {
        $engine = $this->seededInMemoryEngine();

        $query = new SearchQuery(query: '', filters: $filters, sort: ['id' => 'asc']);
        $result = $engine->search('articles', $query);

        self::assertSame($expectedIds, array_column($result->hits, 'id'));
    }

    /**
     * @return iterable<string, array{filters: array<string, mixed>, expectedIds: list<string>}>
     */
    public static function provideInMemoryFilterCases(): iterable
    {
        yield 'scalar where on nested field' => [
            'filters' => ['author.name' => 'Diogo'],
            'expectedIds' => ['1', '3'],
        ];

        yield 'scalar where inside array tags field' => [
            'filters' => ['tags' => 'fts'],
            'expectedIds' => ['2', '3'],
        ];

        yield 'whereIn with multiple values' => [
            'filters' => ['category' => ['search', 'go']],
            'expectedIds' => ['3', '4'],
        ];

        yield 'empty whereIn matches nothing' => [
            'filters' => ['category' => []],
            'expectedIds' => [],
        ];
    }

    public function testInMemoryDeleteAndFlush(): void
    {
        $engine = $this->seededInMemoryEngine();

        $engine->delete('articles', ['1', '3']);
        $afterDelete = $engine->search('articles', SearchQuery::create());
        self::assertSame(2, $afterDelete->total);
        self::assertSame(['2', '4'], array_column($afterDelete->hits, 'id'));

        $engine->flush('articles');
        $afterFlush = $engine->search('articles', SearchQuery::create());
        self::assertTrue($afterFlush->isEmpty());
        self::assertSame(0, $afterFlush->total);
        self::assertSame(1, $afterFlush->lastPage());
    }

    public function testPostgresSchemaStatementsAndInspectableSearchSql(): void
    {
        $statements = PostgresFullTextEngine::schemaStatements('pgsql', 'neo_search_documents', 'portuguese');

        self::assertCount(2, $statements);
        self::assertStringContainsString('CREATE TABLE IF NOT EXISTS "neo_search_documents"', $statements[0]);
        self::assertStringContainsString('index_name VARCHAR(191) NOT NULL', $statements[0]);
        self::assertStringContainsString('doc_id VARCHAR(191) NOT NULL', $statements[0]);
        self::assertStringContainsString('content TEXT NOT NULL', $statements[0]);
        self::assertStringContainsString('payload JSONB NOT NULL', $statements[0]);
        self::assertStringContainsString('updated_at BIGINT NOT NULL', $statements[0]);
        self::assertStringContainsString("USING GIN (to_tsvector('portuguese', content))", $statements[1]);

        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
        $engine = new PostgresFullTextEngine($pdo, language: 'portuguese');

        $query = SearchQuery::create('busca distribuída')
            ->where('published', true)
            ->whereIn('category', ['php', 'search'])
            ->orderBy('views', 'desc')
            ->paginate(page: 2, perPage: 15);

        $built = $engine->buildSearchSql('articles', $query, 'pgsql');

        self::assertStringContainsString('to_tsvector(:lang, content) @@ plainto_tsquery(:lang, :query)', $built['sql']);
        self::assertStringContainsString('ts_rank(to_tsvector(:lang, content), plainto_tsquery(:lang, :query)) AS search_rank', $built['sql']);
        self::assertStringContainsString("payload->>'published' = :filter_0", $built['sql']);
        self::assertStringContainsString("payload->>'category' IN (:filter_1_0, :filter_1_1)", $built['sql']);
        self::assertStringContainsString("ORDER BY payload->>'views' DESC, doc_id ASC", $built['sql']);
        self::assertStringContainsString('LIMIT :limit OFFSET :offset', $built['sql']);
        self::assertSame('articles', $built['params'][':index_name']);
        self::assertSame('portuguese', $built['params'][':lang']);
        self::assertSame('busca distribuída', $built['params'][':query']);
        self::assertSame('true', $built['params'][':filter_0']);
        self::assertSame('php', $built['params'][':filter_1_0']);
        self::assertSame('search', $built['params'][':filter_1_1']);
        self::assertSame(15, $built['params'][':limit']);
        self::assertSame(15, $built['params'][':offset']);
    }

    public function testPostgresFullTextEngineExecutesOnSqliteMemory(): void
    {
        $pdo = new PDO('sqlite::memory:');
        $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);

        $engine = new PostgresFullTextEngine($pdo);
        $engine->ensureSchema();

        $engine->index('articles', [
            new SearchDocument('articles', '1', [
                'title' => 'NeoFramework Busca Full-Text',
                'body' => 'Indexação rápida com PostgreSQL e SQLite.',
                'category' => 'php',
                'published' => true,
                'views' => 120,
            ]),
            new SearchDocument('articles', '2', [
                'title' => 'Busca em Memória',
                'body' => 'Driver leve de busca para testes rápidos.',
                'category' => 'search',
                'published' => true,
                'views' => 300,
            ]),
            new SearchDocument('articles', '3', [
                'title' => 'Rascunho Interno',
                'body' => 'Busca não publicada.',
                'category' => 'php',
                'published' => false,
                'views' => 999,
            ]),
        ]);

        // Upsert deve atualizar o documento existente sem duplicar
        $engine->index('articles', [
            new SearchDocument('articles', '1', [
                'title' => 'NeoFramework Busca Full-Text Atualizado',
                'body' => 'Indexação rápida com PostgreSQL e SQLite.',
                'category' => 'php',
                'published' => true,
                'views' => 450,
            ]),
        ]);

        $sqliteSql = $engine->buildSearchSql('articles', SearchQuery::create('busca rápida'));
        self::assertStringContainsString("LOWER(content) LIKE :term_0 ESCAPE '\\'", $sqliteSql['sql']);
        self::assertStringContainsString("LOWER(content) LIKE :term_1 ESCAPE '\\'", $sqliteSql['sql']);

        $result = $engine->search(
            'articles',
            SearchQuery::create('busca')
                ->where('published', true)
                ->whereIn('category', ['php', 'search'])
                ->orderBy('views', 'desc')
                ->facets(['category'])
                ->attributes(['id', 'title', 'views']),
        );

        self::assertSame(2, $result->total);
        self::assertCount(2, $result->hits);
        self::assertSame('1', $result->hits[0]['id']);
        self::assertSame('NeoFramework Busca Full-Text Atualizado', $result->hits[0]['title']);
        self::assertSame(['id', 'title', 'views'], array_keys($result->hits[0]));
        self::assertSame('2', $result->hits[1]['id']);
        self::assertSame(['category' => ['php' => 1, 'search' => 1]], $result->facets);

        $engine->delete('articles', ['2']);
        $afterDelete = $engine->search('articles', SearchQuery::create('busca'));
        self::assertSame(2, $afterDelete->total);
        self::assertSame(['1', '3'], array_column($afterDelete->hits, 'id'));

        $engine->flush('articles');
        $afterFlush = $engine->search('articles', SearchQuery::create());
        self::assertSame(0, $afterFlush->total);
        self::assertSame([], $afterFlush->hits);
    }

    public function testPostgresEngineRejectsInvalidTableName(): void
    {
        $pdo = new PDO('sqlite::memory:');

        $this->expectException(InvalidArgumentException::class);
        new PostgresFullTextEngine($pdo, 'invalid-table; DROP TABLE x');
    }

    private function seededInMemoryEngine(): InMemorySearchEngine
    {
        $engine = new InMemorySearchEngine();
        $engine->index('articles', [
            new SearchDocument('articles', '1', [
                'title' => 'PHP 8.4 Attributes',
                'category' => 'php',
                'published' => true,
                'views' => 250,
                'tags' => ['neo', 'orm'],
                'author' => ['name' => 'Diogo'],
            ]),
            new SearchDocument('articles', '2', [
                'title' => 'NeoFramework Queue Workers',
                'category' => 'php',
                'published' => true,
                'views' => 120,
                'tags' => ['neo', 'fts'],
                'author' => ['name' => 'Ana'],
            ]),
            new SearchDocument('articles', '3', [
                'title' => 'Full-Text Search Engine',
                'category' => 'search',
                'published' => true,
                'views' => 500,
                'tags' => ['neo', 'fts'],
                'author' => ['name' => 'Diogo'],
            ]),
            new SearchDocument('articles', '4', [
                'title' => 'Draft Go Microservice',
                'category' => 'go',
                'published' => false,
                'views' => 900,
                'tags' => ['api'],
                'author' => ['name' => 'Carlos'],
            ]),
        ]);

        return $engine;
    }
}
