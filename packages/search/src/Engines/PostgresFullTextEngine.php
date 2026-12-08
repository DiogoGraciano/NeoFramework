<?php
declare(strict_types=1);

namespace NeoFramework\Search\Engines;

use InvalidArgumentException;
use JsonException;
use NeoFramework\Search\SearchEngineInterface;
use NeoFramework\Search\SearchException;
use NeoFramework\Search\SearchQuery;
use NeoFramework\Search\SearchResult;
use PDO;
use PDOStatement;
use Throwable;

/**
 * Engine de busca full-text em banco relacional via PDO (PostgreSQL GIN/tsvector e fallback SQLite LIKE).
 */
final class PostgresFullTextEngine implements SearchEngineInterface
{
    private readonly string $driver;
    private readonly string $table;
    private readonly string $language;

    public function __construct(
        private readonly PDO $pdo,
        string $table = 'neo_search_documents',
        string $language = 'simple',
    ) {
        self::assertValidIdentifier($table, 'table name');
        self::assertValidIdentifier($language, 'full-text language');

        $rawDriver = $this->pdo->getAttribute(PDO::ATTR_DRIVER_NAME);
        $driver = is_string($rawDriver) ? strtolower($rawDriver) : '';
        if ($driver !== 'pgsql' && $driver !== 'sqlite') {
            throw new InvalidArgumentException("Unsupported PDO driver for PostgresFullTextEngine: '{$driver}'.");
        }

        $this->driver = $driver;
        $this->table = $table;
        $this->language = $language;
    }

    public function ensureSchema(): void
    {
        foreach (self::schemaStatements($this->driver, $this->table, $this->language) as $statement) {
            $this->pdo->exec($statement);
        }
    }

    /**
     * @return list<string>
     */
    public static function schemaStatements(
        string $driver = 'pgsql',
        string $table = 'neo_search_documents',
        string $language = 'simple',
    ): array {
        self::assertValidIdentifier($table, 'table name');
        self::assertValidIdentifier($language, 'full-text language');

        $normalizedDriver = strtolower($driver);
        if ($normalizedDriver !== 'pgsql' && $normalizedDriver !== 'sqlite') {
            throw new InvalidArgumentException("Unsupported PDO driver for PostgresFullTextEngine: '{$driver}'.");
        }

        $quotedTable = "\"{$table}\"";

        if ($normalizedDriver === 'pgsql') {
            $ginIndex = "\"{$table}_content_gin_idx\"";

            return [
                "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
                . 'index_name VARCHAR(191) NOT NULL, '
                . 'doc_id VARCHAR(191) NOT NULL, '
                . 'content TEXT NOT NULL, '
                . 'payload JSONB NOT NULL, '
                . 'updated_at BIGINT NOT NULL, '
                . 'PRIMARY KEY (index_name, doc_id)'
                . ')',
                "CREATE INDEX IF NOT EXISTS {$ginIndex} ON {$quotedTable} USING GIN (to_tsvector('{$language}', content))",
            ];
        }

        $sqliteIndex = "\"{$table}_index_name_idx\"";

        return [
            "CREATE TABLE IF NOT EXISTS {$quotedTable} ("
            . 'index_name TEXT NOT NULL, '
            . 'doc_id TEXT NOT NULL, '
            . 'content TEXT NOT NULL, '
            . 'payload TEXT NOT NULL, '
            . 'updated_at INTEGER NOT NULL, '
            . 'PRIMARY KEY (index_name, doc_id)'
            . ')',
            "CREATE INDEX IF NOT EXISTS {$sqliteIndex} ON {$quotedTable} (index_name)",
        ];
    }

    public function index(string $index, array $documents): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if ($documents === []) {
            return;
        }

        $table = $this->quotedTable();
        $payloadExpr = $this->driver === 'pgsql' ? 'CAST(:payload AS jsonb)' : ':payload';

        $sql = "INSERT INTO {$table} (index_name, doc_id, content, payload, updated_at) "
            . "VALUES (:index_name, :doc_id, :content, {$payloadExpr}, :updated_at) "
            . 'ON CONFLICT (index_name, doc_id) DO UPDATE SET '
            . 'content = EXCLUDED.content, '
            . 'payload = EXCLUDED.payload, '
            . 'updated_at = EXCLUDED.updated_at';

        $stmt = $this->pdo->prepare($sql);
        $now = time();

        $startedTransaction = false;
        if (!$this->pdo->inTransaction()) {
            $startedTransaction = $this->pdo->beginTransaction();
        }

        try {
            foreach ($documents as $document) {
                $record = array_merge($document->attributes, ['id' => $document->id]);
                $content = mb_strtolower(LocalSearchHelper::flattenAttributes($document->attributes), 'UTF-8');

                try {
                    $payloadJson = json_encode($record, JSON_THROW_ON_ERROR);
                } catch (JsonException $exception) {
                    throw new SearchException('Failed to encode document payload for storage: ' . $exception->getMessage(), 0, $exception);
                }

                $stmt->bindValue(':index_name', $index, PDO::PARAM_STR);
                $stmt->bindValue(':doc_id', $document->id, PDO::PARAM_STR);
                $stmt->bindValue(':content', $content, PDO::PARAM_STR);
                $stmt->bindValue(':payload', $payloadJson, PDO::PARAM_STR);
                $stmt->bindValue(':updated_at', $now, PDO::PARAM_INT);
                $stmt->execute();
            }

            if ($startedTransaction) {
                $this->pdo->commit();
            }
        } catch (Throwable $exception) {
            if ($startedTransaction && $this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }

            throw $exception;
        }
    }

    public function delete(string $index, array $ids): void
    {
        LocalSearchHelper::assertValidIndex($index);

        if ($ids === []) {
            return;
        }

        $placeholders = [];
        $bindings = [':index_name' => $index];
        $i = 0;

        foreach ($ids as $id) {
            if (trim($id) === '') {
                throw new InvalidArgumentException('Document ID for deletion cannot be empty.');
            }

            $param = ":id_{$i}";
            $placeholders[] = $param;
            $bindings[$param] = $id;
            $i++;
        }

        $table = $this->quotedTable();
        $stmt = $this->pdo->prepare(
            "DELETE FROM {$table} WHERE index_name = :index_name AND doc_id IN (" . implode(', ', $placeholders) . ')',
        );

        foreach ($bindings as $param => $value) {
            $stmt->bindValue($param, $value, PDO::PARAM_STR);
        }

        $stmt->execute();
    }

    public function flush(string $index): void
    {
        LocalSearchHelper::assertValidIndex($index);

        $table = $this->quotedTable();
        $stmt = $this->pdo->prepare("DELETE FROM {$table} WHERE index_name = :index_name");
        $stmt->bindValue(':index_name', $index, PDO::PARAM_STR);
        $stmt->execute();
    }

    public function search(string $index, SearchQuery $query): SearchResult
    {
        LocalSearchHelper::assertValidIndex($index);
        $startedAt = (float) hrtime(true);

        if ($this->driver === 'pgsql') {
            return $this->searchPostgres($index, $query, $startedAt);
        }

        return $this->searchSqlite($index, $query, $startedAt);
    }

    /**
     * Constrói a query SQL de busca e seus parâmetros (inspecionável para testes e depuração).
     *
     * @return array{sql: string, params: array<string, mixed>}
     */
    public function buildSearchSql(string $index, SearchQuery $query, ?string $driver = null): array
    {
        LocalSearchHelper::assertValidIndex($index);

        $targetDriver = strtolower($driver ?? $this->driver);
        if ($targetDriver !== 'pgsql' && $targetDriver !== 'sqlite') {
            throw new InvalidArgumentException("Unsupported driver '{$targetDriver}' in buildSearchSql().");
        }

        if ($targetDriver === 'pgsql') {
            return $this->buildPostgresSearchSql($index, $query);
        }

        return $this->buildSqliteSearchSql($index, $query);
    }

    /**
     * @return array{sql: string, params: array<string, mixed>}
     */
    private function buildPostgresSearchSql(string $index, SearchQuery $query): array
    {
        $table = $this->quotedTable();
        $params = [':index_name' => $index];
        $where = ['index_name = :index_name'];

        $hasSearchText = trim($query->query) !== '';
        if ($hasSearchText) {
            $params[':lang'] = $this->language;
            $params[':query'] = trim($query->query);
            $rankExpr = 'ts_rank(to_tsvector(:lang, content), plainto_tsquery(:lang, :query)) AS search_rank';
            $where[] = 'to_tsvector(:lang, content) @@ plainto_tsquery(:lang, :query)';
        } else {
            $rankExpr = '1.0 AS search_rank';
        }

        $filterIndex = 0;
        foreach ($query->filters as $field => $value) {
            $textExpr = self::postgresJsonTextExpression($field);

            if (is_array($value)) {
                if ($value === []) {
                    $where[] = '1 = 0';
                    continue;
                }

                $inParams = [];
                foreach (array_values($value) as $itemIndex => $item) {
                    $param = ":filter_{$filterIndex}_{$itemIndex}";
                    $inParams[] = $param;
                    $params[$param] = self::stringifyFilterParam($item);
                }

                $where[] = "{$textExpr} IN (" . implode(', ', $inParams) . ')';
                $filterIndex++;
                continue;
            }

            if ($value === null) {
                $where[] = "{$textExpr} IS NULL";
                continue;
            }

            $param = ":filter_{$filterIndex}";
            $params[$param] = self::stringifyFilterParam($value);
            $where[] = "{$textExpr} = {$param}";
            $filterIndex++;
        }

        $orderClauses = [];
        foreach ($query->sort as $field => $direction) {
            $textExpr = self::postgresJsonTextExpression($field);
            $dirSql = $direction === 'desc' ? 'DESC' : 'ASC';
            $orderClauses[] = "{$textExpr} {$dirSql}";
        }

        if ($orderClauses === []) {
            if ($hasSearchText) {
                $orderClauses[] = 'search_rank DESC';
            }
            $orderClauses[] = 'doc_id ASC';
        } else {
            $orderClauses[] = 'doc_id ASC';
        }

        $params[':limit'] = $query->perPage;
        $params[':offset'] = $query->offset();

        $sql = "SELECT doc_id, payload, {$rankExpr} "
            . "FROM {$table} "
            . 'WHERE ' . implode(' AND ', $where) . ' '
            . 'ORDER BY ' . implode(', ', $orderClauses) . ' '
            . 'LIMIT :limit OFFSET :offset';

        return [
            'sql' => $sql,
            'params' => $params,
        ];
    }

    /**
     * @return array{sql: string, params: array<string, mixed>}
     */
    private function buildSqliteSearchSql(string $index, SearchQuery $query): array
    {
        $table = $this->quotedTable();
        $params = [':index_name' => $index];
        $where = ['index_name = :index_name'];

        $tokens = LocalSearchHelper::tokenize($query->query);
        foreach ($tokens as $indexPos => $token) {
            $param = ":term_{$indexPos}";
            $where[] = "LOWER(content) LIKE {$param} ESCAPE '\\'";
            $params[$param] = '%' . self::escapeLike($token) . '%';
        }

        $sql = "SELECT doc_id, content, payload FROM {$table} WHERE " . implode(' AND ', $where);

        return [
            'sql' => $sql,
            'params' => $params,
        ];
    }

    private function searchPostgres(string $index, SearchQuery $query, float $startedAt): SearchResult
    {
        $built = $this->buildPostgresSearchSql($index, $query);

        $table = $this->quotedTable();
        $wherePos = strpos($built['sql'], ' WHERE ');
        $orderPos = strrpos($built['sql'], ' ORDER BY ');
        $whereSegment = ($wherePos !== false && $orderPos !== false)
            ? substr($built['sql'], $wherePos, $orderPos - $wherePos)
            : '';

        $countParams = $built['params'];
        unset($countParams[':limit'], $countParams[':offset']);

        $countStmt = $this->pdo->prepare("SELECT COUNT(*) FROM {$table}{$whereSegment}");
        $this->bindParams($countStmt, $countParams);
        $countStmt->execute();
        $total = (int) $countStmt->fetchColumn();

        $stmt = $this->pdo->prepare($built['sql']);
        $this->bindParams($stmt, $built['params']);
        $stmt->execute();

        $hits = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row) || !is_string($row['payload'] ?? null)) {
                continue;
            }

            $record = json_decode($row['payload'], true);
            if (!is_array($record)) {
                continue;
            }

            $hits[] = LocalSearchHelper::projectAttributes($record, $query->attributes);
        }

        $facets = [];
        if ($query->facets !== []) {
            $facetStmt = $this->pdo->prepare("SELECT payload FROM {$table}{$whereSegment}");
            $this->bindParams($facetStmt, $countParams);
            $facetStmt->execute();

            /** @var list<array<string, mixed>> $records */
            $records = [];
            while (($row = $facetStmt->fetch(PDO::FETCH_ASSOC)) !== false) {
                if (!is_array($row) || !is_string($row['payload'] ?? null)) {
                    continue;
                }
                $decoded = json_decode($row['payload'], true);
                if (is_array($decoded)) {
                    $records[] = $decoded;
                }
            }

            $facets = LocalSearchHelper::computeFacets($records, $query->facets);
        }

        $elapsedMs = round((hrtime(true) - $startedAt) / 1_000_000, 3);

        return new SearchResult(
            hits: $hits,
            total: max(0, $total),
            page: $query->page,
            perPage: $query->perPage,
            facets: $facets,
            processingTimeMs: max(0.0, $elapsedMs),
        );
    }

    private function searchSqlite(string $index, SearchQuery $query, float $startedAt): SearchResult
    {
        $built = $this->buildSqliteSearchSql($index, $query);
        $stmt = $this->pdo->prepare($built['sql']);
        $this->bindParams($stmt, $built['params']);
        $stmt->execute();

        /** @var array<string, array<string, mixed>> $records */
        $records = [];
        while (($row = $stmt->fetch(PDO::FETCH_ASSOC)) !== false) {
            if (!is_array($row) || !is_string($row['payload'] ?? null)) {
                continue;
            }

            $decoded = json_decode($row['payload'], true);
            if (!is_array($decoded)) {
                continue;
            }

            $docId = (string) ($row['doc_id'] ?? '');
            $records[$docId] = $decoded;
        }

        return LocalSearchHelper::executeQuery($records, $query, $startedAt);
    }

    /**
     * @param array<string, mixed> $params
     */
    private function bindParams(PDOStatement $stmt, array $params): void
    {
        foreach ($params as $name => $value) {
            if (is_int($value)) {
                $stmt->bindValue($name, $value, PDO::PARAM_INT);
            } elseif ($value === null) {
                $stmt->bindValue($name, null, PDO::PARAM_NULL);
            } else {
                $stmt->bindValue($name, (string) $value, PDO::PARAM_STR);
            }
        }
    }

    private static function postgresJsonTextExpression(string $field): string
    {
        $segments = explode('.', $field);
        foreach ($segments as $segment) {
            self::assertValidIdentifier($segment, 'filter or sort field');
        }

        if (count($segments) === 1) {
            return "payload->>'{$segments[0]}'";
        }

        return "payload #>> '{" . implode(',', $segments) . "}'";
    }

    private static function stringifyFilterParam(mixed $value): string
    {
        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return (string) $value;
    }

    private static function escapeLike(string $value): string
    {
        return str_replace(['\\', '%', '_'], ['\\\\', '\\%', '\\_'], $value);
    }

    private function quotedTable(): string
    {
        return "\"{$this->table}\"";
    }

    private static function assertValidIdentifier(string $identifier, string $label): void
    {
        if (preg_match('/^[A-Za-z_][A-Za-z0-9_]*$/D', $identifier) !== 1) {
            throw new InvalidArgumentException("Invalid PostgresFullTextEngine {$label}: '{$identifier}'.");
        }
    }
}
