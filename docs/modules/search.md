# Busca Full-Text

O módulo `NeoFramework\Search` fornece uma camada unificada de indexação e busca full-text multi-driver para o NeoFramework Core, com suporte a **Meilisearch**, **Typesense**, **Elasticsearch / OpenSearch**, **PostgreSQL FTS** (`PDO` com fallback SQLite) e **InMemorySearchEngine**, além de indexação e exclusão assíncronas via filas.

## Instalação

```bash
composer require neoframework/search
```

A extensão `ext-pdo` é opcional e necessária apenas ao utilizar `PostgresFullTextEngine`.

## Entidades indexáveis e construção de consultas

Implemente `SearchableInterface` nas entidades que serão indexadas e utilize o query builder imutável `SearchQuery` para definir termos, filtros, ordenação, facetas, projeção de atributos e paginação:

```php
<?php
declare(strict_types=1);

use NeoFramework\Search\SearchableInterface;
use NeoFramework\Search\SearchQuery;

final readonly class Article implements SearchableInterface
{
    public function __construct(
        public string $id,
        public string $title,
        public string $category,
        public bool $published,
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
            'published' => $this->published,
        ];
    }
}

$query = SearchQuery::create('neoframework')
    ->where('published', true)
    ->whereIn('category', ['php', 'architecture'])
    ->orderBy('title', 'asc')
    ->facets(['category'])
    ->attributes(['id', 'title', 'category'])
    ->paginate(page: 1, perPage: 20);
```

Também é possível indexar documentos manualmente com `new SearchDocument(index: 'articles', id: '1', attributes: [...])`.

## Engines disponíveis (`SearchEngineInterface`)

### `MeilisearchEngine`

Comunica via HTTP REST PSR-18 com `/indexes/{index}/documents`, `/documents/delete-batch` e `/search`:

```php
use NeoFramework\Search\Engines\MeilisearchEngine;

$engine = new MeilisearchEngine(
    host: 'http://127.0.0.1:7700',
    apiKey: $meiliKey,
    primaryKey: 'id', // padrão
);
```

### `TypesenseEngine`

Usa importação em NDJSON (`/documents/import?action=upsert`) e busca em `/collections/{index}/documents/search`:

```php
use NeoFramework\Search\Engines\TypesenseEngine;

$engine = new TypesenseEngine(
    host: 'http://127.0.0.1:8108',
    apiKey: $typesenseKey,
    queryBy: 'title,body', // padrão: '*'
);
```

### `ElasticsearchEngine` (compatível com OpenSearch)

Utiliza `_bulk` (NDJSON), `_delete_by_query` e `_search` DSL, com autenticação por `apiKey` (`Authorization: ApiKey ...`) ou `username`/`password` (Basic Auth):

```php
use NeoFramework\Search\Engines\ElasticsearchEngine;

$engine = new ElasticsearchEngine(
    host: 'https://search.example.com:9200',
    apiKey: $elasticApiKey,
);
```

### `PostgresFullTextEngine`

Armazena os documentos na tabela `neo_search_documents` com coluna `JSONB` e índice GIN (`to_tsvector`) no PostgreSQL, além de fallback automático com `LIKE` no SQLite para desenvolvimento e testes locais:

```php
use NeoFramework\Search\Engines\PostgresFullTextEngine;

$engine = new PostgresFullTextEngine(
    pdo: $pdo,
    table: 'neo_search_documents', // padrão
    language: 'portuguese', // padrão: 'simple'
);
$engine->ensureSchema();
```

Use `$engine->buildSearchSql($index, $query)` para inspecionar a query SQL gerada e seus parâmetros em testes ou depuração.

### `InMemorySearchEngine`

Mantém índices em memória com tokenização case-insensitive, pontuação por relevância, filtros `where`/`whereIn`, ordenação, facetas e paginação — ideal para testes unitários sem infraestrutura externa:

```php
use NeoFramework\Search\Engines\InMemorySearchEngine;

$engine = new InMemorySearchEngine();
```

## `SearchManager` e indexação assíncrona em fila

`SearchManager` registra múltiplas engines nomeadas e executa indexação/remoção de forma síncrona ou enfileirando `IndexDocumentJob` e `DeleteDocumentJob` em qualquer `NeoFramework\Core\Jobs\Interfaces\Client`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Search\Engines\InMemorySearchEngine;
use NeoFramework\Search\Engines\MeilisearchEngine;
use NeoFramework\Search\Jobs\DeleteDocumentJob;
use NeoFramework\Search\Jobs\IndexDocumentJob;
use NeoFramework\Search\SearchManager;

$manager = new SearchManager(
    engines: [
        'meilisearch' => new MeilisearchEngine('http://127.0.0.1:7700', $meiliKey),
        'memory' => new InMemorySearchEngine(),
    ],
    default: 'meilisearch',
    queue: $queueClient,
    queueAsync: true,
    queueName: 'search',
);

// No bootstrap do worker de filas:
IndexDocumentJob::setManagerResolver(static fn (): SearchManager => $manager);
DeleteDocumentJob::setManagerResolver(static fn (): SearchManager => $manager);

// Despacha IndexDocumentJob na fila 'search':
$manager->index($article);

// Busca na engine padrão (ou passe engine: 'memory' como terceiro argumento):
$result = $manager->search('articles', $query);

// SearchResult expõe hits, total, page, perPage, facets, processingTimeMs, lastPage() e isEmpty()
$hits = $result->hits;
$lastPage = $result->lastPage();
```

Além de `index()` e `search()`, o `SearchManager` expõe `indexOn()`, `delete()`, `deleteIds()`, `flush()`, `registerEngine()`, `setDefault()`, `hasEngine()`, `engine()` e `default()`. Falhas de configuração ou respostas inválidas das engines lançam `NeoFramework\Search\SearchException`.

> [!NOTE]
> Quando `queueAsync: true` estiver habilitado, lembre-se de registrar `IndexDocumentJob::setManagerResolver(...)` e `DeleteDocumentJob::setManagerResolver(...)` durante a inicialização dos workers de fila; caso contrário, a execução do job lançará `SearchException`.

Veja também [Filas e agendamentos](/guide/queues-scheduling) para executar e monitorar workers no NeoFramework.
