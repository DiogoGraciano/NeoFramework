<?php
declare(strict_types=1);

namespace NeoFramework\Search\Jobs;

use Closure;
use NeoFramework\Core\Abstract\Job;

/**
 * Job de fila para remoção assíncrona de documentos em uma engine de busca.
 */
final class DeleteDocumentJob extends Job
{
    /** @var (Closure(): mixed)|null */
    private static ?Closure $managerResolver = null;

    /**
     * @param list<string> $ids
     */
    public function __construct(
        public readonly string $index,
        public readonly array $ids,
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
        $manager->engine($this->engine)->delete($this->index, $this->ids);
    }
}
