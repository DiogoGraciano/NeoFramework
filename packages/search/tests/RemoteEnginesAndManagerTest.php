<?php
declare(strict_types=1);

namespace NeoFramework\Search\Tests;

use GuzzleHttp\Psr7\Response as Psr7Response;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\JobProcessor;
use NeoFramework\Core\Testing\FakeDispatcher;
use NeoFramework\Core\Testing\FakeQueue;
use NeoFramework\Search\Engines\ElasticsearchEngine;
use NeoFramework\Search\Engines\InMemorySearchEngine;
use NeoFramework\Search\Engines\MeilisearchEngine;
use NeoFramework\Search\Engines\TypesenseEngine;
use NeoFramework\Search\Jobs\DeleteDocumentJob;
use NeoFramework\Search\Jobs\IndexDocumentJob;
use NeoFramework\Search\SearchableInterface;
use NeoFramework\Search\SearchDocument;
use NeoFramework\Search\SearchException;
use NeoFramework\Search\SearchManager;
use NeoFramework\Search\SearchQuery;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

final class RemoteEnginesAndManagerTest extends TestCase
{
    protected function tearDown(): void
    {
        IndexDocumentJob::setManagerResolver(null);
        DeleteDocumentJob::setManagerResolver(null);
        parent::tearDown();
    }

    public function testMeilisearchEngineIndexDeleteFlushAndSearch(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $http = $this->httpStub([
            new Psr7Response(202, [], '{"taskUid":1}'),
            new Psr7Response(202, [], '{"taskUid":2}'),
            new Psr7Response(202, [], '{"taskUid":3}'),
            new Psr7Response(200, [], json_encode([
                'hits' => [
                    ['id' => '1', 'title' => 'NeoFramework Search', 'category' => 'php'],
                ],
                'totalHits' => 25,
                'page' => 2,
                'hitsPerPage' => 10,
                'processingTimeMs' => 3.5,
                'facetDistribution' => [
                    'category' => ['php' => 15, 'search' => 10],
                ],
            ], JSON_THROW_ON_ERROR)),
        ], $requests);

        $engine = new MeilisearchEngine('https://meili.test/', 'meili_secret', $http);

        $engine->index('articles', [
            new SearchDocument('articles', '1', ['title' => 'NeoFramework Search', 'category' => 'php']),
        ]);
        $engine->delete('articles', ['1', '2']);
        $engine->flush('articles');

        $result = $engine->search(
            'articles',
            SearchQuery::create('neo')
                ->where('published', true)
                ->whereIn('category', ['php', 'search'])
                ->orderBy('views', 'desc')
                ->facets(['category'])
                ->attributes(['id', 'title'])
                ->paginate(page: 2, perPage: 10),
        );

        self::assertCount(4, $requests);

        // 1. Index
        self::assertSame('POST', $requests[0]->getMethod());
        self::assertSame('https://meili.test/indexes/articles/documents', (string) $requests[0]->getUri());
        self::assertSame('Bearer meili_secret', $requests[0]->getHeaderLine('Authorization'));
        $indexPayload = json_decode((string) $requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([['title' => 'NeoFramework Search', 'category' => 'php', 'id' => '1']], $indexPayload);

        // 2. Delete batch
        self::assertSame('POST', $requests[1]->getMethod());
        self::assertSame('https://meili.test/indexes/articles/documents/delete-batch', (string) $requests[1]->getUri());
        self::assertSame(['1', '2'], json_decode((string) $requests[1]->getBody(), true, 512, JSON_THROW_ON_ERROR));

        // 3. Flush
        self::assertSame('DELETE', $requests[2]->getMethod());
        self::assertSame('https://meili.test/indexes/articles/documents', (string) $requests[2]->getUri());

        // 4. Search
        self::assertSame('POST', $requests[3]->getMethod());
        self::assertSame('https://meili.test/indexes/articles/search', (string) $requests[3]->getUri());
        $searchBody = json_decode((string) $requests[3]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('neo', $searchBody['q']);
        self::assertSame(2, $searchBody['page']);
        self::assertSame(10, $searchBody['hitsPerPage']);
        self::assertSame(['published = true', 'category IN ["php", "search"]'], $searchBody['filter']);
        self::assertSame(['views:desc'], $searchBody['sort']);
        self::assertSame(['category'], $searchBody['facets']);
        self::assertSame(['id', 'title'], $searchBody['attributesToRetrieve']);

        self::assertSame(25, $result->total);
        self::assertSame(3, $result->lastPage());
        self::assertSame(['category' => ['php' => 15, 'search' => 10]], $result->facets);
        self::assertSame(3.5, $result->processingTimeMs);
        self::assertSame('1', $result->hits[0]['id']);
    }

    public function testTypesenseEngineNdjsonImportDeleteFlushAndSearch(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $http = $this->httpStub([
            new Psr7Response(200, [], "{\"success\":true}\n{\"success\":true}\n"),
            new Psr7Response(200, [], '{"id":"1"}'),
            new Psr7Response(200, [], '{"num_deleted":2}'),
            new Psr7Response(200, [], '{"num_deleted":10}'),
            new Psr7Response(200, [], json_encode([
                'found' => 1,
                'page' => 1,
                'request_params' => ['per_page' => 5],
                'search_time_ms' => 2,
                'hits' => [
                    ['document' => ['id' => '9', 'title' => 'Typesense Fast']],
                ],
                'facet_counts' => [
                    [
                        'field_name' => 'category',
                        'counts' => [
                            ['value' => 'search', 'count' => 1],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ], $requests);

        $engine = new TypesenseEngine('https://ts.test', 'ts_key', $http, queryBy: 'title,body');

        $engine->index('products', [
            new SearchDocument('products', '1', ['title' => 'Item 1']),
            new SearchDocument('products', '2', ['title' => 'Item 2']),
        ]);
        $engine->delete('products', ['1']);
        $engine->delete('products', ['2', '3']);
        $engine->flush('products');

        $result = $engine->search(
            'products',
            SearchQuery::create('fast')
                ->where('active', true)
                ->whereIn('category', ['search', 'db'])
                ->orderBy('price', 'asc')
                ->facets(['category'])
                ->attributes(['id', 'title'])
                ->paginate(page: 1, perPage: 5),
        );

        self::assertCount(5, $requests);

        // 1. NDJSON Import
        self::assertSame('POST', $requests[0]->getMethod());
        self::assertSame('https://ts.test/collections/products/documents/import?action=upsert', (string) $requests[0]->getUri());
        self::assertSame('ts_key', $requests[0]->getHeaderLine('X-TYPESENSE-API-KEY'));
        self::assertSame(
            "{\"title\":\"Item 1\",\"id\":\"1\"}\n{\"title\":\"Item 2\",\"id\":\"2\"}\n",
            (string) $requests[0]->getBody(),
        );

        // 2. Single Delete
        self::assertSame('DELETE', $requests[1]->getMethod());
        self::assertSame('https://ts.test/collections/products/documents/1', (string) $requests[1]->getUri());

        // 3. Batch Filter Delete
        self::assertSame('DELETE', $requests[2]->getMethod());
        self::assertSame(
            'https://ts.test/collections/products/documents?filter_by=id%3A%3D%5B2%2C3%5D',
            (string) $requests[2]->getUri(),
        );

        // 4. Flush
        self::assertSame('DELETE', $requests[3]->getMethod());
        self::assertSame('https://ts.test/collections/products/documents?truncate=true', (string) $requests[3]->getUri());

        // 5. Search
        self::assertSame('GET', $requests[4]->getMethod());
        $queryString = $requests[4]->getUri()->getQuery();
        parse_str($queryString, $params);
        self::assertSame('fast', $params['q']);
        self::assertSame('title,body', $params['query_by']);
        self::assertSame('active:=true && category:=[search,db]', $params['filter_by']);
        self::assertSame('price:asc', $params['sort_by']);
        self::assertSame('category', $params['facet_by']);
        self::assertSame('id,title', $params['include_fields']);
        self::assertSame('1', $params['page']);
        self::assertSame('5', $params['per_page']);

        self::assertSame(1, $result->total);
        self::assertSame([['id' => '9', 'title' => 'Typesense Fast']], $result->hits);
        self::assertSame(['category' => ['search' => 1]], $result->facets);
        self::assertSame(2.0, $result->processingTimeMs);
    }

    public function testTypesenseImportFailureLineThrowsSearchException(): void
    {
        $requests = [];
        $http = $this->httpStub([
            new Psr7Response(200, [], "{\"success\":true}\n{\"success\":false,\"error\":\"Field price must be float\"}\n"),
        ], $requests);

        $engine = new TypesenseEngine('https://ts.test', 'ts_key', $http);

        $this->expectException(SearchException::class);
        $this->expectExceptionMessage('Field price must be float');

        $engine->index('products', [
            new SearchDocument('products', '1', ['title' => 'Ok']),
            new SearchDocument('products', '2', ['title' => 'Broken']),
        ]);
    }

    public function testElasticsearchEngineBulkDslAndBasicOrApiKeyAuth(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $http = $this->httpStub([
            new Psr7Response(200, [], '{"errors":false,"items":[{"index":{"_id":"1","status":201}}]}'),
            new Psr7Response(200, [], '{"errors":false,"items":[{"delete":{"_id":"1","status":200}}]}'),
            new Psr7Response(200, [], '{"deleted":5}'),
            new Psr7Response(200, [], json_encode([
                'took' => 7,
                'hits' => [
                    'total' => ['value' => 12, 'relation' => 'eq'],
                    'hits' => [
                        [
                            '_id' => '42',
                            '_source' => ['title' => 'OpenSearch Ready', 'category' => 'search'],
                        ],
                    ],
                ],
                'aggregations' => [
                    'category' => [
                        'buckets' => [
                            ['key' => 'search', 'doc_count' => 8],
                            ['key' => 'php', 'doc_count' => 4],
                        ],
                    ],
                ],
            ], JSON_THROW_ON_ERROR)),
        ], $requests);

        $engine = new ElasticsearchEngine(
            host: 'https://elastic.test:9200',
            username: 'elastic',
            password: 'secret',
            httpClient: $http,
        );

        $engine->index('logs', [
            new SearchDocument('logs', '1', ['message' => 'Started']),
        ]);
        $engine->delete('logs', ['1']);
        $engine->flush('logs');

        $result = $engine->search(
            'logs',
            SearchQuery::create('opensearch')
                ->where('env', 'prod')
                ->whereIn('category', ['search', 'php'])
                ->orderBy('created_at', 'desc')
                ->facets(['category'])
                ->attributes(['id', 'title'])
                ->paginate(page: 2, perPage: 5),
        );

        self::assertCount(4, $requests);
        $expectedBasic = 'Basic ' . base64_encode('elastic:secret');

        // 1. Bulk index NDJSON
        self::assertSame('POST', $requests[0]->getMethod());
        self::assertSame('https://elastic.test:9200/_bulk', (string) $requests[0]->getUri());
        self::assertSame($expectedBasic, $requests[0]->getHeaderLine('Authorization'));
        self::assertSame('application/x-ndjson', $requests[0]->getHeaderLine('Content-Type'));
        self::assertSame(
            "{\"index\":{\"_index\":\"logs\",\"_id\":\"1\"}}\n{\"message\":\"Started\"}\n",
            (string) $requests[0]->getBody(),
        );

        // 2. Bulk delete NDJSON
        self::assertSame('POST', $requests[1]->getMethod());
        self::assertSame('https://elastic.test:9200/_bulk', (string) $requests[1]->getUri());
        self::assertSame(
            "{\"delete\":{\"_index\":\"logs\",\"_id\":\"1\"}}\n",
            (string) $requests[1]->getBody(),
        );

        // 3. Flush (_delete_by_query)
        self::assertSame('POST', $requests[2]->getMethod());
        self::assertSame('https://elastic.test:9200/logs/_delete_by_query', (string) $requests[2]->getUri());
        self::assertSame('{"query":{"match_all":{}}}', (string) $requests[2]->getBody());

        // 4. Search DSL
        self::assertSame('POST', $requests[3]->getMethod());
        self::assertSame('https://elastic.test:9200/logs/_search', (string) $requests[3]->getUri());
        $dsl = json_decode((string) $requests[3]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame(5, $dsl['from']);
        self::assertSame(5, $dsl['size']);
        self::assertSame([['multi_match' => ['query' => 'opensearch', 'fields' => ['*']]]], $dsl['query']['bool']['must']);
        self::assertSame([
            ['term' => ['env' => 'prod']],
            ['terms' => ['category' => ['search', 'php']]],
        ], $dsl['query']['bool']['filter']);
        self::assertSame([['created_at' => ['order' => 'desc']]], $dsl['sort']);
        self::assertSame(['id', 'title'], $dsl['_source']);
        self::assertSame(['category' => ['terms' => ['field' => 'category']]], $dsl['aggs']);

        self::assertSame(12, $result->total);
        self::assertSame(3, $result->lastPage());
        self::assertSame([['id' => '42', 'title' => 'OpenSearch Ready', 'category' => 'search']], $result->hits);
        self::assertSame(['category' => ['search' => 8, 'php' => 4]], $result->facets);
        self::assertSame(7.0, $result->processingTimeMs);
    }

    public function testElasticsearchApiKeyHeaderAndHttpFailureThrowsSearchException(): void
    {
        /** @var list<RequestInterface> $requests */
        $requests = [];
        $http = $this->httpStub([
            new Psr7Response(401, [], '{"error":{"reason":"missing authentication credentials"}}'),
        ], $requests);

        $engine = new ElasticsearchEngine('https://elastic.test', apiKey: 'encoded_api_key', httpClient: $http);

        try {
            $engine->flush('articles');
            self::fail('Expected SearchException for HTTP 401.');
        } catch (SearchException $exception) {
            self::assertSame(401, $exception->getCode());
            self::assertStringContainsString('missing authentication credentials', $exception->getMessage());
            self::assertSame('ApiKey encoded_api_key', $requests[0]->getHeaderLine('Authorization'));
        }
    }

    public function testElasticsearchBulkItemErrorThrowsSearchException(): void
    {
        $requests = [];
        $http = $this->httpStub([
            new Psr7Response(200, [], json_encode([
                'errors' => true,
                'items' => [
                    ['index' => ['_id' => '1', 'status' => 400, 'error' => ['type' => 'mapper_parsing_exception', 'reason' => 'failed to parse field']]],
                ],
            ], JSON_THROW_ON_ERROR)),
        ], $requests);

        $engine = new ElasticsearchEngine('https://elastic.test', httpClient: $http);

        $this->expectException(SearchException::class);
        $this->expectExceptionMessage('failed to parse field');
        $engine->index('logs', [new SearchDocument('logs', '1', ['bad' => 'value'])]);
    }

    public function testSearchManagerNamedEnginesSwitchingAndErrors(): void
    {
        $primary = new InMemorySearchEngine();
        $secondary = new InMemorySearchEngine();
        $secondary->index('articles', [
            new SearchDocument('articles', '99', ['title' => 'Secondary Engine Hit']),
        ]);

        $manager = (new SearchManager())
            ->registerEngine('primary', $primary)
            ->registerEngine('secondary', $secondary);

        self::assertTrue($manager->hasEngine('primary'));
        self::assertTrue($manager->hasEngine('secondary'));
        self::assertFalse($manager->hasEngine('unknown'));
        self::assertSame($primary, $manager->default());
        self::assertSame($secondary, $manager->engine('secondary'));
        self::assertSame(1, $manager->search('articles', SearchQuery::create('secondary'), 'secondary')->total);

        $manager->setDefault('secondary');
        self::assertSame($secondary, $manager->default());
        self::assertSame(1, $manager->search('articles', SearchQuery::create('secondary'))->total);

        $this->expectException(SearchException::class);
        $manager->engine('missing');
    }

    public function testMeilisearchTransportFailureThrowsSearchException(): void
    {
        $http = new class () implements ClientInterface {
            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                throw new class ('Connection refused') extends RuntimeException implements ClientExceptionInterface {
                };
            }
        };

        $engine = new MeilisearchEngine('http://127.0.0.1:7700', null, $http);

        $this->expectException(SearchException::class);
        $this->expectExceptionMessage('Connection refused');
        $engine->search('articles', SearchQuery::create('neo'));
    }

    public function testSearchManagerSyncAndAsyncQueueDispatchAndJobExecution(): void
    {
        $memory = new InMemorySearchEngine();
        $syncManager = new SearchManager(['memory' => $memory]);

        $article1 = new TestArticle('10', 'NeoFramework Sync', 'php');
        $article2 = new TestArticle('20', 'Search Queue Async', 'search');

        $syncManager->index($article1, SearchDocument::fromSearchable($article2));
        $syncResult = $syncManager->search('articles', SearchQuery::create('sync'));
        self::assertSame(1, $syncResult->total);
        self::assertSame('10', $syncResult->hits[0]['id']);

        $syncManager->delete($article1);
        self::assertSame(0, $syncManager->search('articles', SearchQuery::create('sync'))->total);
        $syncManager->flush('articles');
        self::assertSame(0, $syncManager->search('articles', SearchQuery::create())->total);

        // Agora modo assíncrono com FakeQueue + JobProcessor
        $queue = new FakeQueue();
        $dispatcher = new FakeDispatcher();
        $asyncEngine = new InMemorySearchEngine();
        $asyncManager = new SearchManager(
            engines: ['memory' => $asyncEngine],
            default: 'memory',
            queue: $queue,
            queueAsync: true,
            queueName: 'search',
        );

        IndexDocumentJob::setManagerResolver(static fn (): SearchManager => $asyncManager);
        DeleteDocumentJob::setManagerResolver(static fn (): SearchManager => $asyncManager);

        $asyncManager->index($article1, $article2);

        // Ainda não foi indexado sincronamente
        self::assertSame(0, $asyncManager->search('articles', SearchQuery::create())->total);

        $queue->assertPushedTimes(IndexDocumentJob::class, 1);
        $queue->assertPushed(
            IndexDocumentJob::class,
            static fn (JobEntity $job, string $queueName): bool => $queueName === 'search'
                && ($job->getArgs()['index'] ?? null) === 'articles'
                && count($job->getArgs()['documents'] ?? []) === 2,
        );

        $indexJobEntity = $queue->dequeue('search');
        self::assertInstanceOf(JobEntity::class, $indexJobEntity);

        // Garante round-trip JSON como acontece em drivers persistentes (Database/Redis/AMQP)
        $rehydratedIndexJob = JobEntity::fromJson($indexJobEntity->toJson());

        $processor = new JobProcessor($queue, $dispatcher);
        self::assertTrue($processor->processJob($rehydratedIndexJob, 'search'));

        $afterWorkerIndex = $asyncManager->search('articles', SearchQuery::create('neoframework'));
        self::assertSame(1, $afterWorkerIndex->total);
        self::assertSame('10', $afterWorkerIndex->hits[0]['id']);

        // Remoção assíncrona
        $asyncManager->delete($article1);
        $queue->assertPushedTimes(DeleteDocumentJob::class, 1);

        $deleteJobEntity = $queue->dequeue('search');
        self::assertInstanceOf(JobEntity::class, $deleteJobEntity);
        $rehydratedDeleteJob = JobEntity::fromJson($deleteJobEntity->toJson());

        self::assertTrue($processor->processJob($rehydratedDeleteJob, 'search'));
        self::assertSame(0, $asyncManager->search('articles', SearchQuery::create('neoframework'))->total);
        self::assertSame(1, $asyncManager->search('articles', SearchQuery::create('async'))->total);
    }

    public function testIndexDocumentJobThrowsWhenManagerResolverIsMissing(): void
    {
        $job = new IndexDocumentJob('articles', [['id' => '1', 'attributes' => ['title' => 'X']]]);

        $this->expectException(SearchException::class);
        $this->expectExceptionMessage('No SearchManager resolver configured');
        $job->handle();
    }

    public function testDeleteDocumentJobThrowsWhenManagerResolverIsMissing(): void
    {
        $job = new DeleteDocumentJob('articles', ['1']);

        $this->expectException(SearchException::class);
        $this->expectExceptionMessage('No SearchManager resolver configured');
        $job->handle();
    }

    /**
     * @param list<ResponseInterface|Throwable> $responses
     * @param list<RequestInterface> $captured
     */
    private function httpStub(array $responses, array &$captured): ClientInterface
    {
        return new class ($responses, $captured) implements ClientInterface {
            /**
             * @param list<ResponseInterface|Throwable> $responses
             * @param list<RequestInterface> $captured
             */
            public function __construct(
                private array $responses,
                private array &$captured,
            ) {
            }

            public function sendRequest(RequestInterface $request): ResponseInterface
            {
                $this->captured[] = $request;
                $next = array_shift($this->responses);
                if ($next instanceof Throwable) {
                    throw $next;
                }

                if (!$next instanceof ResponseInterface) {
                    throw new RuntimeException('No stubbed HTTP response remaining.');
                }

                return $next;
            }
        };
    }
}

final readonly class TestArticle implements SearchableInterface
{
    public function __construct(
        private string $id,
        private string $title,
        private string $category,
    ) {
    }

    public function searchIndex(): string
    {
        return 'articles';
    }

    public function searchId(): string
    {
        return $this->id;
    }

    public function toSearchableArray(): array
    {
        return [
            'title' => $this->title,
            'category' => $this->category,
        ];
    }
}
