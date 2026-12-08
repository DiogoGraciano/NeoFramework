# Schema, tipos e seeders

## Declarando um Model

Crie uma classe em `App/Models/` herdando de `Diogodg\Neoorm\Abstract\Model`. O diretório é varrido recursivamente seguindo PSR-4 (`App/Models/Billing/Invoice.php` → `App\Models\Billing\Invoice`), ignorando `Generated/`.

```php
<?php
declare(strict_types=1);

namespace App\Models;

use App\Models\Generated\StateTable;
use Diogodg\Neoorm\Abstract\Model;
use Diogodg\Neoorm\Migrations\Col;
use Diogodg\Neoorm\Migrations\Table;

/**
 * @extends Model<StateTable>
 */
final class State extends Model
{
    public const table = 'state';

    public static function table(): Table
    {
        return Table::make(self::table, comment: 'Tabela de estados')
            ->columns([
                'id'           => Col::id(),
                'name'         => Col::varchar(120)->notNull(),
                'abbreviation' => Col::char(2)->notNull(),
                'country'      => Col::int()->notNull()->references(Country::class),
                'ibge'         => Col::int()->unique(),
            ]);
    }
}
```

A anotação `@extends Model<StateTable>` dá tipo concreto para `State::ref()` sem criar dependência fatal antes da primeira execução do gerador.

## Fábricas de colunas (`Col`)

`Col` é **imutável** — você pode reutilizar definições como molde sem efeito colateral:

```php
$dinheiro = Col::decimal(19, 4)->notNull()->default(0);

'saldo'  => $dinheiro,
'limite' => $dinheiro->comment('Limite de crédito'), // não altera $dinheiro
```

### Atalhos comuns

- `Col::id()` — `INT` chave primária com auto incremento
- `Col::bigId()` — `BIGINT` chave primária com auto incremento
- `Col::fk(OutroModel::class)` — `INT NOT NULL` com foreign key referenciando a tabela do model

### Tipos disponíveis

- **Inteiros:** `tinyInt()`, `smallInt()`, `mediumInt()`, `int()`, `bigInt()`
- **Decimais e ponto flutuante:** `decimal($precision, $scale)`, `float()`, `double()`
- **Booleano:** `boolean()`
- **Texto:** `char($n)`, `varchar($n)`, `tinyText()`, `text()`, `mediumText()`, `longText()`
- **Datas e horas:** `date()`, `time()`, `dateTime()`, `timestamp()`, `timestampTz()`, `year()`
- **Estruturados e identificadores:** `json()`, `jsonb()`, `uuid()`, `enum($valores)`
- **Binários:** `binary($n)`, `varBinary($n)`, `tinyBlob()`, `blob()`, `mediumBlob()`, `longBlob()`, `bytea()`
- **Tipo customizado:** `Col::type('INT UNSIGNED')`

### Modificadores encadeáveis

`notNull()`, `nullable()`, `primary()`, `unique()`, `autoIncrement()`, `unsigned()`, `index()`, `default($value)`, `defaultRaw($sql)`, `defaultNull()`, `comment($text)`, `collation($name)`, `references(OutroModel::class)`.

## Constraints e opções de tabela (`Table`)

```php
Table::make('produto_categoria')
    ->columns([
        'produto'   => Col::int()->notNull(),
        'categoria' => Col::int()->notNull(),
        'nota'      => Col::decimal(3, 1),
    ])
    ->primary(['produto', 'categoria'])             // chave primária composta
    ->unique('pc_nota_unique', ['produto', 'nota']) // unicidade multi-coluna
    ->index('pc_nota_index', ['nota'])              // índice composto
    ->check('nota >= 0')                            // CHECK constraint
    ->foreignKey('outra', ['a', 'b'], ['x', 'y'])   // foreign key composta
    ->timestamps();                                 // created_at + updated_at
```

A ordem das chamadas não importa; a validação completa acontece no `build()`.

## Geração de tipos (`model:types` / `generate:types`)

```bash
php neof model:types
# ou: vendor/bin/neoorm generate:types
```

O gerador lê os models **sem abrir conexão com o banco** e escreve em `App/Models/Generated/`:

```text
App/Models/Generated/
├── Tables.php               # Tables::users(), Tables::state(), ...
├── UsersTable.php           # $u->email — referências tipadas de coluna
├── Rows/UsersRow.php        # final readonly, com fromRow() e toArray()
├── Inserts/UsersInsert.php  # construtor com argumentos nomeados
└── Enums/UsersStatus.php    # enum PHP para colunas ENUM
```

**Versione `App/Models/Generated/` no Git** e valide no CI para garantir que não há drift entre os models, os arquivos gerados e as anotações `@extends Model<XTable>`:

```bash
php neof model:types --check
```

## Seeders

Seeders vivem em `App/Seeders/` (um arquivo por tabela) e herdam de `Diogodg\Neoorm\Migrations\Seed\Seeder`:

```php
<?php
declare(strict_types=1);

namespace App\Seeders;

use App\Models\Generated\Inserts\StateInsert;
use App\Models\Generated\Tables;
use App\Models\State;
use Diogodg\Neoorm\Migrations\Seed\Seeder;
use Diogodg\Neoorm\Query\Executor;

final class StateSeeder extends Seeder
{
    public static function table(): string
    {
        return State::table;
    }

    public function run(Executor $db): void
    {
        if ($db->select()->from(Tables::state())->count() > 0) {
            return;
        }

        $db->insert(Tables::state())
            ->values(new StateInsert(name: 'Acre', abbreviation: 'AC', country: 1, ibge: 12))
            ->values(new StateInsert(name: 'Alagoas', abbreviation: 'AL', country: 1, ibge: 27))
            ->execute();
    }
}
```

Execute pela CLI:

```bash
php neof db:seed                    # todos os seeders, na ordem topológica das FKs
php neof db:seed --tables=state     # somente tabelas específicas
```

- O `Executor $db` recebido é o `Tx` de uma transação aberta por `db:seed`: se um seeder falhar, nenhum dado parcial é persistido.
- A ordem de execução é calculada automaticamente pelo grafo de foreign keys (`country` roda antes de `state`).
- Seeders devem ser **idempotentes** para poderem ser reexecutados com segurança.
