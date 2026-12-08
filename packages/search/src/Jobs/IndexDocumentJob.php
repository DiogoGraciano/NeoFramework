<?php
declare(strict_types=1);

namespace NeoFramework\Search\Jobs;

use Closure;
use NeoFramework\Core\Abstract\Job;
use NeoFramework\Search\SearchDocument;

/**
 * Job de fila para indexação assíncrona de documentos em uma engine de busca.
 */
final class IndexDocumentJob extends Job
{
    /** @var (Closure(): mixed)|null */
    private static ?Closure $managerResolver = null;

    /**
     * @param list<SearchDocument|array<string, mixed>> $documents
     */
    public function __construct(
        public readonly string $index,
        public readonly array $documents,
        public readonly ?string $engine = null,
    ) {
    }

    /**
     * @param (callable(): mixed)|null $resolver
     */
    public static function setManagerResolver(?callable $resolver): void
    {
        self::$managerResolver = $resolver !== null ? Closure::fromCallable($resolver) : null;
    }

    public function handle(): void
    {
        $manager = SearchJobHelper::resolveManager(self::$managerResolver, self::class);

        $normalized = [];
        foreach ($this->documents as $document) {
            if ($document instanceof SearchDocument) {
                $normalized[] = $document;
                continue;
            }

            $normalized[] = SearchDocument::fromArray(array_merge($document, [
                'index' => $document['index'] ?? $this->index,
            ]));
        }

        $manager->engine($this->engine)->index($this->index, $normalized);
    }
}
