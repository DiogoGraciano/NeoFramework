<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use InvalidArgumentException;

/**
 * Broadcaster WebSocket com gerenciamento de inscrições por sala/canal e limpeza de conexões.
 */
final class WebSocketBroadcaster implements BroadcasterInterface
{
    /** @var array<string, string|int> */
    private array $connectionIds = [];

    /** @var array<string, array<string, true>> */
    private array $channelSubscribers = [];

    /** @var array<string, array<string, true>> */
    private array $connectionChannels = [];

    public function __construct(private readonly WebSocketServerInterface $server)
    {
    }

    public function subscribe(string|int $connectionId, string $channel): void
    {
        if ($channel === '' || trim($channel) === '') {
            throw new InvalidArgumentException('WebSocket channel cannot be empty.');
        }

        $key = (string) $connectionId;
        $this->connectionIds[$key] = $connectionId;
        $this->channelSubscribers[$channel][$key] = true;
        $this->connectionChannels[$key][$channel] = true;
    }

    public function unsubscribe(string|int $connectionId, string $channel): void
    {
        $key = (string) $connectionId;

        unset($this->channelSubscribers[$channel][$key]);
        if (($this->channelSubscribers[$channel] ?? []) === []) {
            unset($this->channelSubscribers[$channel]);
        }

        unset($this->connectionChannels[$key][$channel]);
        if (($this->connectionChannels[$key] ?? []) === []) {
            unset($this->connectionChannels[$key], $this->connectionIds[$key]);
        }
    }

    public function disconnect(string|int $connectionId, bool $close = false): void
    {
        $key = (string) $connectionId;
        $channels = array_keys($this->connectionChannels[$key] ?? []);

        foreach ($channels as $channel) {
            unset($this->channelSubscribers[$channel][$key]);
            if (($this->channelSubscribers[$channel] ?? []) === []) {
                unset($this->channelSubscribers[$channel]);
            }
        }

        unset($this->connectionChannels[$key], $this->connectionIds[$key]);

        if ($close) {
            $this->server->close($connectionId);
        }
    }

    /**
     * @return list<string|int>
     */
    public function subscribers(string $channel): array
    {
        $subscribers = [];
        foreach (array_keys($this->channelSubscribers[$channel] ?? []) as $key) {
            if (isset($this->connectionIds[$key])) {
                $subscribers[] = $this->connectionIds[$key];
            }
        }

        return $subscribers;
    }

    /**
     * @return list<string>
     */
    public function channelsFor(string|int $connectionId): array
    {
        return array_keys($this->connectionChannels[(string) $connectionId] ?? []);
    }

    public function publish(BroadcastMessage $message): void
    {
        $subscribers = $this->subscribers($message->channel);
        if ($subscribers === []) {
            return;
        }

        $payload = $message->toJsonEnvelope();

        foreach ($subscribers as $connectionId) {
            if (!$this->server->hasConnection($connectionId) || !$this->server->push($connectionId, $payload)) {
                $this->disconnect($connectionId);
            }
        }
    }
}
