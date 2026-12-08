<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Pagination;

use NeoFramework\Serializer\Normalizer;
use NeoFramework\Serializer\SerializationContext;

/**
 * Helpers internos compartilhados pelos envelopes de paginação.
 *
 * @internal
 */
final class PaginationLinks
{
    /**
     * @param iterable<mixed> $items
     *
     * @return list<mixed>
     */
    public static function normalizeItems(
        iterable $items,
        Normalizer $normalizer,
        SerializationContext $context,
    ): array {
        $itemContext = $context->withDepth($context->depth + 1);
        $data = [];
        foreach ($items as $item) {
            $data[] = $normalizer->normalize($item, $itemContext);
        }

        return $data;
    }

    /**
     * @param array<string, int|string> $params
     */
    public static function withQuery(string $basePath, array $params): string
    {
        [$withoutFragment, $fragment] = array_pad(explode('#', $basePath, 2), 2, null);
        [$path, $existingQuery] = array_pad(explode('?', $withoutFragment, 2), 2, null);

        $query = [];
        if ($existingQuery !== null && $existingQuery !== '') {
            parse_str($existingQuery, $query);
        }

        $merged = [...$query, ...$params];
        $queryString = http_build_query($merged);
        $url = $queryString === '' ? $path : $path . '?' . $queryString;

        return $fragment !== null ? $url . '#' . $fragment : $url;
    }
}
