<?php
declare(strict_types=1);

namespace NeoFramework\Inspector;

use JsonSerializable;

final readonly class InspectorEntry implements JsonSerializable
{
    public float $recordedAt;

    /**
     * @param array<string,mixed> $payload
     * @param list<string>        $tags
     */
    public function __construct(
        public string $id,
        public string $batchId,
        public EntryType $type,
        public string $summary,
        public ?float $durationMs = null,
        public ?string $status = null,
        public array $payload = [],
        public array $tags = [],
        ?float $recordedAt = null,
    ) {
        $this->recordedAt = $recordedAt ?? microtime(true);
    }

    /**
     * @param array<string,mixed> $data
     */
    public static function fromArray(array $data): self
    {
        $rawType = $data['type'] ?? '';
        $type = $rawType instanceof EntryType
            ? $rawType
            : EntryType::from((string) $rawType);

        $rawDuration = $data['durationMs'] ?? $data['duration_ms'] ?? null;
        $rawStatus = $data['status'] ?? null;
        $rawPayload = $data['payload'] ?? [];
        $rawTags = $data['tags'] ?? [];
        $rawRecordedAt = $data['recordedAt'] ?? $data['recorded_at'] ?? null;

        $payload = [];
        if (is_array($rawPayload)) {
            foreach ($rawPayload as $key => $value) {
                $payload[(string) $key] = $value;
            }
        }

        $tags = [];
        if (is_array($rawTags)) {
            foreach ($rawTags as $tag) {
                $tags[] = (string) $tag;
            }
        }

        return new self(
            id: (string) ($data['id'] ?? ''),
            batchId: (string) ($data['batchId'] ?? $data['batch_id'] ?? ''),
            type: $type,
            summary: (string) ($data['summary'] ?? ''),
            durationMs: $rawDuration === null ? null : (float) $rawDuration,
            status: $rawStatus === null ? null : (string) $rawStatus,
            payload: $payload,
            tags: $tags,
            recordedAt: $rawRecordedAt === null ? null : (float) $rawRecordedAt,
        );
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'batchId' => $this->batchId,
            'type' => $this->type->value,
            'summary' => $this->summary,
            'durationMs' => $this->durationMs,
            'status' => $this->status,
            'payload' => $this->payload,
            'tags' => $this->tags,
            'recordedAt' => $this->recordedAt,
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
