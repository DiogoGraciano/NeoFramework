<?php
declare(strict_types=1);

namespace NeoFramework\Search;

/**
 * Contrato para entidades ou modelos que podem ser indexados em engines de busca.
 */
interface SearchableInterface
{
    public function searchIndex(): string;

    public function searchId(): string;

    /**
     * @return array<string, mixed>
     */
    public function toSearchableArray(): array;
}
