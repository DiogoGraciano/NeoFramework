<?php
declare(strict_types=1);

namespace NeoFramework\Search\Jobs;

use Closure;
use NeoFramework\Search\SearchException;
use NeoFramework\Search\SearchManager;

/**
 * Helper interno para resolução de SearchManager em jobs assíncronos de indexação.
 *
 * @internal
 */
final class SearchJobHelper
{
    /**
     * @param (Closure(): mixed)|null $resolver
     */
    public static function resolveManager(?Closure $resolver, string $jobClass): SearchManager
    {
        if ($resolver === null) {
            throw new SearchException("No SearchManager resolver configured for {$jobClass}.");
        }

        $manager = $resolver();
        if (!$manager instanceof SearchManager) {
            throw new SearchException("{$jobClass} resolver must return an instance of " . SearchManager::class . '.');
        }

        return $manager;
    }
}
