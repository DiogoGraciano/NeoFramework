<?php
declare(strict_types=1);

namespace NeoFramework\Search\Engines;

use InvalidArgumentException;
use NeoFramework\Search\SearchQuery;
use NeoFramework\Search\SearchResult;

/**
 * Helper interno compartilhado entre InMemorySearchEngine e PostgresFullTextEngine.
 *
 * @internal
 */
final class LocalSearchHelper
{
    public static function assertValidIndex(string $index): void
    {
        if (trim($index) === '') {
            throw new InvalidArgumentException('Search index name cannot be empty.');
        }
    }

    /**
     * @param array<string, mixed> $attributes
     */
    public static function flattenAttributes(array $attributes): string
    {
        $parts = [];
        self::collectTextParts($attributes, $parts);

        return implode(' ', $parts);
    }

    /**
     * @return list<string>
     */
    public static function tokenize(string $text): array
    {
        $normalized = mb_strtolower(trim($text), 'UTF-8');
        if ($normalized === '') {
            return [];
        }

        $tokens = preg_split('/[^\p{L}\p{N}]+/u', $normalized, -1, PREG_SPLIT_NO_EMPTY);
        if ($tokens === false) {
            return [];
        }

        return $tokens;
    }

    /**
     * @param array<string, mixed> $attributes
     * @param list<string> $queryTokens
     */
    public static function scoreDocument(array $attributes, array $queryTokens, string $normalizedQuery): float
    {
        if ($queryTokens === []) {
            return 1.0;
        }

        $text = self::flattenAttributes($attributes);
        $docTokens = self::tokenize($text);
        if ($docTokens === []) {
            return 0.0;
        }

        $uniqueQueryTokens = array_values(array_unique($queryTokens));
        $matchedDistinct = 0;
        $score = 0.0;

        foreach ($uniqueQueryTokens as $queryToken) {
            $tokenScore = 0.0;

            foreach ($docTokens as $docToken) {
                if ($docToken === $queryToken) {
                    $tokenScore += 3.0;
                } elseif (str_starts_with($docToken, $queryToken)) {
                    $tokenScore += 1.5;
                }
            }

            if ($tokenScore > 0.0) {
                $matchedDistinct++;
                $score += $tokenScore;
            }
        }

        if ($matchedDistinct === 0) {
            return 0.0;
        }

        $score += ($matchedDistinct / count($uniqueQueryTokens)) * 10.0;

        if (count($queryTokens) > 1 && $normalizedQuery !== '' && str_contains(mb_strtolower($text, 'UTF-8'), $normalizedQuery)) {
            $score += 5.0;
        }

        return $score;
    }

    /**
     * @param array<string, mixed> $record
     * @param array<string, mixed> $filters
     */
    public static function matchesFilters(array $record, array $filters): bool
    {
        foreach ($filters as $field => $expected) {
            $actual = self::extractFieldValue($record, $field);

            if (is_array($expected)) {
                if ($expected === []) {
                    return false;
                }

                if (is_array($actual)) {
                    $matched = false;
                    foreach ($actual as $item) {
                        if (in_array($item, $expected, true)) {
                            $matched = true;
                            break;
                        }
                    }

                    if (!$matched) {
                        return false;
                    }
                } elseif (!in_array($actual, $expected, true)) {
                    return false;
                }

                continue;
            }

            if (is_array($actual)) {
                if (!in_array($expected, $actual, true)) {
                    return false;
                }
            } elseif ($actual !== $expected) {
                return false;
            }
        }

        return true;
    }

    /**
     * @param array<string, array<string, mixed>> $records
     */
    public static function executeQuery(array $records, SearchQuery $query, float $startedAtNs): SearchResult
    {
        $normalizedQuery = mb_strtolower(trim($query->query), 'UTF-8');
        $queryTokens = self::tokenize($query->query);

        /** @var list<array{record: array<string, mixed>, score: float, order: int}> $matched */
        $matched = [];
        $order = 0;

        foreach ($records as $record) {
            if (!self::matchesFilters($record, $query->filters)) {
                continue;
            }

            $score = self::scoreDocument($record, $queryTokens, $normalizedQuery);
            if ($queryTokens !== [] && $score <= 0.0) {
                continue;
            }

            $matched[] = [
                'record' => $record,
                'score' => $score,
                'order' => $order++,
            ];
        }

        self::sortEntries($matched, $query->sort);

        $facets = self::computeFacets(
            array_map(static fn (array $entry): array => $entry['record'], $matched),
            $query->facets,
        );
        $total = count($matched);
        $sliced = array_slice($matched, $query->offset(), $query->perPage);

        $hits = [];
        foreach ($sliced as $entry) {
            $hits[] = self::projectAttributes($entry['record'], $query->attributes);
        }

        $elapsedMs = round((hrtime(true) - $startedAtNs) / 1_000_000, 3);

        return new SearchResult(
            hits: $hits,
            total: $total,
            page: $query->page,
            perPage: $query->perPage,
            facets: $facets,
            processingTimeMs: max(0.0, $elapsedMs),
        );
    }

    /**
     * @param array<string, mixed> $record
     */
    public static function extractFieldValue(array $record, string $field): mixed
    {
        if (array_key_exists($field, $record)) {
            return $record[$field];
        }

        if (!str_contains($field, '.')) {
            return null;
        }

        $current = $record;
        foreach (explode('.', $field) as $segment) {
            if (!is_array($current) || !array_key_exists($segment, $current)) {
                return null;
            }

            $current = $current[$segment];
        }

        return $current;
    }

    /**
     * @param array<string, mixed> $data
     * @param list<string> $parts
     */
    private static function collectTextParts(array $data, array &$parts): void
    {
        foreach ($data as $value) {
            if (is_string($value)) {
                $trimmed = trim($value);
                if ($trimmed !== '') {
                    $parts[] = $trimmed;
                }
            } elseif (is_int($value) || is_float($value)) {
                $parts[] = (string) $value;
            } elseif (is_bool($value)) {
                $parts[] = $value ? 'true' : 'false';
            } elseif (is_array($value)) {
                self::collectTextParts($value, $parts);
            }
        }
    }

    /**
     * @param list<array{record: array<string, mixed>, score: float, order: int}> $entries
     * @param array<string, 'asc'|'desc'> $sort
     */
    private static function sortEntries(array &$entries, array $sort): void
    {
        if ($entries === []) {
            return;
        }

        usort(
            $entries,
            static function (array $a, array $b) use ($sort): int {
                foreach ($sort as $field => $direction) {
                    $va = self::extractFieldValue($a['record'], $field);
                    $vb = self::extractFieldValue($b['record'], $field);

                    if ($va === $vb) {
                        continue;
                    }

                    if ($va === null) {
                        return 1;
                    }

                    if ($vb === null) {
                        return -1;
                    }

                    if ((is_int($va) || is_float($va)) && (is_int($vb) || is_float($vb))) {
                        $cmp = $va <=> $vb;
                    } elseif (is_bool($va) && is_bool($vb)) {
                        $cmp = (int) $va <=> (int) $vb;
                    } else {
                        $cmp = strcmp((string) $va, (string) $vb);
                    }

                    if ($cmp !== 0) {
                        return $direction === 'desc' ? -$cmp : $cmp;
                    }
                }

                $scoreCmp = $b['score'] <=> $a['score'];
                if ($scoreCmp !== 0) {
                    return $scoreCmp;
                }

                return $a['order'] <=> $b['order'];
            },
        );
    }

    /**
     * @param list<array<string, mixed>> $records
     * @param list<string> $facetFields
     * @return array<string, array<string, int>>
     */
    public static function computeFacets(array $records, array $facetFields): array
    {
        if ($facetFields === []) {
            return [];
        }

        $facets = [];

        foreach ($facetFields as $field) {
            /** @var array<string, int> $counts */
            $counts = [];

            foreach ($records as $record) {
                $value = self::extractFieldValue($record, $field);
                if ($value === null) {
                    continue;
                }

                $rawValues = is_array($value) ? $value : [$value];
                $seenInDoc = [];

                foreach ($rawValues as $item) {
                    $key = self::stringifyFacetValue($item);
                    if ($key === null || isset($seenInDoc[$key])) {
                        continue;
                    }

                    $seenInDoc[$key] = true;
                    $counts[$key] = ($counts[$key] ?? 0) + 1;
                }
            }

            uksort(
                $counts,
                static function (int|string $a, int|string $b) use ($counts): int {
                    $countCmp = $counts[(string) $b] <=> $counts[(string) $a];
                    if ($countCmp !== 0) {
                        return $countCmp;
                    }

                    return strcmp((string) $a, (string) $b);
                },
            );

            $facets[$field] = $counts;
        }

        return $facets;
    }

    private static function stringifyFacetValue(mixed $value): ?string
    {
        if (is_string($value)) {
            return $value;
        }

        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        if (is_bool($value)) {
            return $value ? 'true' : 'false';
        }

        return null;
    }

    /**
     * @param array<string, mixed> $record
     * @param list<string> $attributes
     * @return array<string, mixed>
     */
    public static function projectAttributes(array $record, array $attributes): array
    {
        if ($attributes === []) {
            return $record;
        }

        $projected = [];
        foreach ($attributes as $attribute) {
            if (array_key_exists($attribute, $record)) {
                $projected[$attribute] = $record[$attribute];
            }
        }

        return $projected;
    }
}
