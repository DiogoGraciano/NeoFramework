# NeoFramework Search

Pacote opcional de busca full-text e indexação multi-driver para o NeoFramework Core, com suporte a **Meilisearch**, **Typesense**, **Elasticsearch / OpenSearch**, **PostgreSQL FTS** (`PDO` com fallback SQLite) e **InMemorySearchEngine**, além de indexação e remoção assíncronas via filas (`IndexDocumentJob` e `DeleteDocumentJob`).

```bash
composer require neoframework/search
```

Sugestão opcional: `ext-pdo` é necessária apenas para usar `PostgresFullTextEngine` em PostgreSQL ou SQLite.

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Entidades indexáveis (`SearchableInterface`) e `SearchQuery`

Implemente `SearchableInterface` nos modelos ou DTOs que serão indexados e utilize `SearchQuery` para montar buscas imutáveis com filtros, ordenação, facetas, projeção de atributos e paginação:

```php
use NeoFramework\Search\SearchQuery;
use NeoFramework\Search\SearchableInterface;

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

## Engines disponíveis

### `MeilisearchEngine`

```php
use NeoFramework\Search\Engines\MeilisearchEngine;

$engine = new MeilisearchEngine(
    host: 'http://127.0.0.1:7700',
    apiKey: $meiliKey,
);
```

### `TypesenseEngine`

```php
use NeoFramework\Search\Engines\TypesenseEngine;

$engine = new TypesenseEngine(
    host: 'http://127.0.0.1:8108',
    apiKey: $typesenseKey,
    queryBy: 'title,body',
);
```

### `ElasticsearchEngine` (compatível com OpenSearch)

```php
use NeoFramework\Search\Engines\ElasticsearchEngine;

$engine = new ElasticsearchEngine(
    host: 'https://search.example.com:9200',
    apiKey: $elasticApiKey, // ou username/password para Basic Auth
);
```

### `PostgresFullTextEngine`

Persiste documentos em `neo_search_documents` com índice GIN (`to_tsvector`) no PostgreSQL e fallback com `LIKE` no SQLite para desenvolvimento e testes locais:

```php
use NeoFramework\Search\Engines\PostgresFullTextEngine;

$engine = new PostgresFullTextEngine($pdo, language: 'portuguese');
$engine->ensureSchema();
```

### `InMemorySearchEngine`

Ideal para testes unitários e prototipagem rápida sem dependências externas, com tokenização case-insensitive, ordenação por relevância, filtros `where`/`whereIn`, facetas e paginação:

```php
use NeoFramework\Search\Engines\InMemorySearchEngine;

$engine = new InMemorySearchEngine();
```

## `SearchManager` e indexação assíncrona em fila

`SearchManager` centraliza múltiplas engines nomeadas e permite indexar/remover de forma síncrona ou enfileirando `IndexDocumentJob` e `DeleteDocumentJob` em qualquer `NeoFramework\Core\Jobs\Interfaces\Client`:

```php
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

// Busca usando a engine padrão (ou especifique o nome da engine):
$result = $manager->search('articles', $query);
$hits = $result->hits;
$lastPage = $result->lastPage();
```
