<?php

declare(strict_types=1);

namespace App\Orm;

use Diogodg\Neoorm\Query\Expr\ColumnRef;
use Diogodg\Neoorm\Query\Table;
use Diogodg\Neoorm\Schema\Type\TypeName;
use Diogodg\Neoorm\Schema\Type\TypeSpec;

/** @extends Table<WorldRow> */
final class WorldTable extends Table
{
    public const string NAME = 'world';

    /** @var ColumnRef<int> */
    public readonly ColumnRef $id;

    /** @var ColumnRef<int> */
    public readonly ColumnRef $randomnumber;

    public function __construct(?string $alias = null)
    {
        parent::__construct($alias);
        $qualifier = $alias ?? self::NAME;
        $this->id = new ColumnRef($qualifier, 'id', new TypeSpec(TypeName::Int), true);
        $this->randomnumber = new ColumnRef($qualifier, 'randomnumber', new TypeSpec(TypeName::Int), true);
    }

    public function tableName(): string { return self::NAME; }
    public function rowClass(): string { return WorldRow::class; }
    public function hydrate(array $row): WorldRow { return WorldRow::fromRow($row); }
    public function columnRefs(): array { return ['id' => $this->id, 'randomnumber' => $this->randomnumber]; }
    public function primaryKeyColumns(): array { return ['id']; }
    public function autoIncrementColumn(): ?string { return null; }
    public function requiredInsertColumns(): array { return ['id', 'randomnumber']; }
    public function as(string $alias): static { return new self($alias); }
}
