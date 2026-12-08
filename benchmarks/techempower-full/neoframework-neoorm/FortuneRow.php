<?php

declare(strict_types=1);

namespace App\Orm;

final readonly class FortuneRow
{
    public function __construct(
        public int $id,
        public string $message,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (string) $row['message'],
        );
    }
}
