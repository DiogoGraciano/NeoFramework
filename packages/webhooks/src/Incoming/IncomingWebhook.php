<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Incoming;

final readonly class IncomingWebhook
{
    /**
     * @param array<array-key, mixed> $payload
     * @param array<string, list<string>> $headers
     */
    public function __construct(
        public string $id,
        public string $source,
        public string $event,
        public array $payload,
        public string $rawBody,
        public array $headers,
        public int $receivedAt,
    ) {
    }

    /**
     * @return array{
     *     id: string,
     *     source: string,
     *     event: string,
     *     payload: array<array-key, mixed>,
     *     rawBody: string,
     *     headers: array<string, list<string>>,
     *     receivedAt: int,
     * }
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'source' => $this->source,
            'event' => $this->event,
            'payload' => $this->payload,
            'rawBody' => $this->rawBody,
            'headers' => $this->headers,
            'receivedAt' => $this->receivedAt,
        ];
    }

    /**
     * @param array<string, mixed> $data
     */
    public static function fromArray(array $data): self
    {
        /** @var array<array-key, mixed> $payload */
        $payload = is_array($data['payload'] ?? null) ? $data['payload'] : [];

        /** @var array<string, list<string>> $headers */
        $headers = is_array($data['headers'] ?? null) ? $data['headers'] : [];

        return new self(
            id: is_string($data['id'] ?? null) ? $data['id'] : '',
            source: is_string($data['source'] ?? null) ? $data['source'] : '',
            event: is_string($data['event'] ?? null) ? $data['event'] : '',
            payload: $payload,
            rawBody: is_string($data['rawBody'] ?? null) ? $data['rawBody'] : '',
            headers: $headers,
            receivedAt: is_int($data['receivedAt'] ?? null) ? $data['receivedAt'] : 0,
        );
    }
}
