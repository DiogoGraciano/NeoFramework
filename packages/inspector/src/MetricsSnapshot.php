<?php
declare(strict_types=1);

namespace NeoFramework\Inspector;

use JsonSerializable;

final readonly class MetricsSnapshot implements JsonSerializable
{
    /**
     * @param list<array{summary:string,count:int,avgDurationMs:float,maxDurationMs:float}>           $slowRoutes
     * @param list<array{summary:string,count:int,avgDurationMs:float,maxDurationMs:float}>           $slowQueries
     * @param list<array{id:string,batchId:string,summary:string,status:?string,recordedAt:float}>    $recentExceptions
     */
    public function __construct(
        public int $totalRequests,
        public int $errorCount,
        public float $errorRatePercent,
        public float $p50Ms,
        public float $p95Ms,
        public float $p99Ms,
        public array $slowRoutes,
        public array $slowQueries,
        public int $cacheHits,
        public int $cacheMisses,
        public float $cacheHitRatioPercent,
        public int $failedJobs,
        public array $recentExceptions,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'totalRequests' => $this->totalRequests,
            'errorCount' => $this->errorCount,
            'errorRatePercent' => $this->errorRatePercent,
            'p50Ms' => $this->p50Ms,
            'p95Ms' => $this->p95Ms,
            'p99Ms' => $this->p99Ms,
            'slowRoutes' => $this->slowRoutes,
            'slowQueries' => $this->slowQueries,
            'cacheHits' => $this->cacheHits,
            'cacheMisses' => $this->cacheMisses,
            'cacheHitRatioPercent' => $this->cacheHitRatioPercent,
            'failedJobs' => $this->failedJobs,
            'recentExceptions' => $this->recentExceptions,
        ];
    }

    /**
     * @return array<string,mixed>
     */
    public function jsonSerialize(): array
    {
        return $this->toArray();
    }
}
