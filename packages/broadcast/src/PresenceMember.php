<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use InvalidArgumentException;

/** Representa um membro conectado em um canal de presença. */
final readonly class PresenceMember
{
    /**
     * @param array<string, mixed> $info
     */
    public function __construct(
        public string $id,
        public array $info = [],
        public int $joinedAt = 0,
    ) {
        if ($id === '') {
            throw new InvalidArgumentException('Presence member ID cannot be empty.');
        }
        if ($joinedAt < 0) {
            throw new InvalidArgumentException('Presence member joinedAt cannot be negative.');
        }
    }

    /**
     * @return array{id:string,info:array<string,mixed>,joinedAt:int}
     */
    public function toArray(): array
    {
        return [
            'id' => $this->id,
            'info' => $this->info,
            'joinedAt' => $this->joinedAt,
        ];
    }

    /**
     * @param array<string, mixed> $payload
     */
    public static function fromArray(array $payload): self
    {
        $id = $payload['id'] ?? null;
        if (!is_string($id) || $id === '') {
            throw new InvalidArgumentException('Presence member payload must include a non-empty string id.');
        }

        $info = $payload['info'] ?? [];
        if (!is_array($info)) {
            $info = [];
        }

        /** @var array<string, mixed> $normalizedInfo */
        $normalizedInfo = $info;

        $joinedAt = $payload['joinedAt'] ?? 0;

        return new self(
            id: $id,
            info: $normalizedInfo,
            joinedAt: is_int($joinedAt) ? $joinedAt : (int) $joinedAt,
        );
    }
}
