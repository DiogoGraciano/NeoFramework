<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Transports;

use InvalidArgumentException;
use NeoFramework\Broadcast\PubSubTransportInterface;

/**
 * Transporte pub/sub determinístico em memória para testes unitários de SSE sem bloquear.
 */
final class InMemoryPubSubTransport implements PubSubTransportInterface
{
    /** @var list<array{channel:string,payload:string}> */
    private array $queue = [];

    public function publish(string $channel, string $payload): void
    {
        if ($channel === '') {
            throw new InvalidArgumentException('Pub/sub channel cannot be empty.');
        }

        $this->queue[] = [
            'channel' => $channel,
            'payload' => $payload,
        ];
    }

    /**
     * @param list<string>                    $channels
     * @param callable(string, string): mixed $onMessage
     */
    public function subscribe(array $channels, callable $onMessage): void
    {
        if ($channels === []) {
            return;
        }

        $wanted = array_flip($channels);
        $remaining = [];
        $stopped = false;

        foreach ($this->queue as $entry) {
            if ($stopped || !isset($wanted[$entry['channel']])) {
                $remaining[] = $entry;
                continue;
            }

            if ($onMessage($entry['channel'], $entry['payload']) === false) {
                $stopped = true;
            }
        }

        $this->queue = $remaining;
    }

    /**
     * @param list<string> $channels
     * @return list<array{channel:string,payload:string}>
     */
    public function poll(array $channels, int $limit = 100): array
    {
        if ($channels === [] || $limit < 1) {
            return [];
        }

        $wanted = array_flip($channels);
        $collected = [];
        $remaining = [];

        foreach ($this->queue as $entry) {
            if (count($collected) < $limit && isset($wanted[$entry['channel']])) {
                $collected[] = $entry;
                continue;
            }

            $remaining[] = $entry;
        }

        $this->queue = $remaining;

        return $collected;
    }

    public function pendingCount(?string $channel = null): int
    {
        if ($channel === null) {
            return count($this->queue);
        }

        $count = 0;
        foreach ($this->queue as $entry) {
            if ($entry['channel'] === $channel) {
                $count++;
            }
        }

        return $count;
    }

    public function clear(): void
    {
        $this->queue = [];
    }
}
