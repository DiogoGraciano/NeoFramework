<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

/** Transporte pub/sub subjacente usado por `RedisSseBroadcaster`. */
interface PubSubTransportInterface
{
    public function publish(string $channel, string $payload): void;

    /**
     * @param list<string>                         $channels
     * @param callable(string, string): mixed      $onMessage
     */
    public function subscribe(array $channels, callable $onMessage): void;

    /**
     * @param list<string> $channels
     * @return list<array{channel:string,payload:string}>
     */
    public function poll(array $channels, int $limit = 100): array;
}
