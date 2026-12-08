<?php

declare(strict_types=1);

namespace App\Orm;

use Diogodg\Neoorm\Query\Expr\ColumnRef;
use Diogodg\Neoorm\Query\Table;
use Diogodg\Neoorm\Schema\Type\TypeName;
use Diogodg\Neoorm\Schema\Type\TypeSpec;

/** @extends Table<FortuneRow> */
final class FortuneTable extends Table
{
    public const string NAME = 'fortune';

    /** @var ColumnRef<int> */
    public readonly ColumnRef $id;

    /** @var ColumnRef<string> */
    public readonly ColumnRef $message;

    public function __construct(?string $alias = null)
    {
        parent::__construct($alias);
        $qualifier = $alias ?? self::NAME;
        $this->id = new ColumnRef($qualifier, 'id', new TypeSpec(TypeName::Int), true);
        $this->message = new ColumnRef($qualifier, 'message', new TypeSpec(TypeName::Varchar, length: 2048), true);
    }

    public function tableName(): string { return self::NAME; }
    public function rowClass(): string { return FortuneRow::class; }
    public function hydrate(array $row): FortuneRow { return FortuneRow::fromRow($row); }
    public function columnRefs(): array { return ['id' => $this->id, 'message' => $this->message]; }
    public function primaryKeyColumns(): array { return ['id']; }
    public function autoIncrementColumn(): ?string { return null; }
    public function requiredInsertColumns(): array { return ['id', 'message']; }
    public function as(string $alias): static { return new self($alias); }
}
