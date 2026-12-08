<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use InvalidArgumentException;
use JsonException;
use stdClass;

/** Mensagem imutável de evento publicada em um canal de broadcasting. */
final readonly class BroadcastMessage
{
    /**
     * @param array<string, mixed> $data
     */
    public function __construct(
        public string $channel,
        public string $event,
        public array $data = [],
        public ?string $id = null,
        public bool $private = false,
    ) {
        if ($channel === '' || trim($channel) === '' || preg_match('/[\r\n]/', $channel) === 1) {
            throw new InvalidArgumentException('Broadcast channel cannot be empty or contain line breaks.');
        }

        if ($event === '' || trim($event) === '' || preg_match('/[\r\n]/', $event) === 1) {
            throw new InvalidArgumentException('Broadcast event cannot be empty or contain line breaks.');
        }

        if ($id !== null && ($id === '' || preg_match('/[\r\n]/', $id) === 1)) {
            throw new InvalidArgumentException('Broadcast event ID cannot be empty or contain line breaks.');
        }
    }

    public function isPrivate(): bool
    {
        return $this->private || !Channel::parse($this->channel)->isPublic();
    }

    public function toJsonPayload(): string
    {
        return self::encodeJson($this->data === [] ? new stdClass() : $this->data);
    }

    /**
     * @return array{channel:string,event:string,data:array<string,mixed>,id?:string}
     */
    public function toEnvelope(): array
    {
        $envelope = [
            'channel' => $this->channel,
            'event' => $this->event,
            'data' => $this->data,
        ];

        if ($this->id !== null) {
            $envelope['id'] = $this->id;
        }

        return $envelope;
    }

    public function toJsonEnvelope(): string
    {
        $envelope = [
            'channel' => $this->channel,
            'event' => $this->event,
            'data' => $this->data === [] ? new stdClass() : $this->data,
        ];

        if ($this->id !== null) {
            $envelope['id'] = $this->id;
        }

        return self::encodeJson($envelope);
    }

    public static function encodeJson(mixed $value): string
    {
        try {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        } catch (JsonException $e) {
            throw new BroadcastException('Failed to encode broadcast JSON payload: ' . $e->getMessage(), 0, $e);
        }
    }
}
