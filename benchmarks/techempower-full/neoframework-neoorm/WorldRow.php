<?php

declare(strict_types=1);

namespace App\Orm;

final readonly class WorldRow
{
    public function __construct(
        public int $id,
        public int $randomnumber,
    ) {
    }

    /** @param array<string,mixed> $row */
    public static function fromRow(array $row): self
    {
        return new self(
            (int) $row['id'],
            (int) $row['randomnumber'],
        );
    }

    /** @return array{id:int,randomNumber:int} */
    public function toBenchArray(): array
    {
        return ['id' => $this->id, 'randomNumber' => $this->randomnumber];
    }
}
