# Consultas e transações

## Conexão e referências de tabela

```php
use App\Models\Generated\Tables;
use App\Models\State;
use Diogodg\Neoorm\Query\Database;

$db = Database::fromConfig();

// Duas formas equivalentes de obter a tabela tipada:
$u = Tables::users();
$s = State::ref();

// Com alias (para self-join):
$vizinho = State::ref('vizinho');
```

## Select

```php
use function Diogodg\Neoorm\Query\eq;

$todos    = $db->select()->from($u)->all();                     // list<UsersRow>
$um       = $db->select()->from($u)->where(eq($u->id, 1))->one();       // ?UsersRow
$obrig    = $db->select()->from($u)->where(eq($u->id, 1))->oneOrFail(); // UsersRow ou lança
$total    = $db->select()->from($u)->count();                   // int
$stream   = $db->select()->from($u)->cursor();                  // Generator<UsersRow>
```

## Condições e expressões

```php
use Diogodg\Neoorm\Query\Op;
use function Diogodg\Neoorm\Query\{
    asc, between, desc, eq, gt, gte, ilike, inArray,
    isNotNull, isNull, like, lt, lte, ne, notBetween,
    notInArray, notLike, sql
};

$rows = $db->select()->from($u)
    ->where(Op::and(
        gte($u->age, 18),
        Op::or(
            ilike($u->name, 'd%'),
            inArray($u->status, ['active', 'trial']),
        ),
        isNotNull($u->email),
    ))
    ->all();
```

- `ilike()` compila para `ILIKE` no PostgreSQL e `LOWER(a) LIKE LOWER(b)` no MySQL/SQLite.
- `eq($col, null)` e `ne($col, null)` lançam exceção cedo — use sempre `isNull($col)` e `isNotNull($col)`.
- `sql()` permite expressões SQL explícitas mantendo todos os valores como parâmetros vinculados (binds):

```php
->where(sql('LENGTH(name) > ?', 10))
```

## Ordenação, paginação e agrupamento

```php
use Diogodg\Neoorm\Query\Func;
use Diogodg\Neoorm\Query\Expr\{Aliased, NullsPlacement};
use function Diogodg\Neoorm\Query\{asc, desc, gt};

$pagina = $db->select()->from($u)
    ->orderBy(desc($u->created_at, NullsPlacement::Last), asc($u->name))
    ->limit(20)
    ->offset(40)
    ->all();

$porStatus = $db->selectFields([$u->status, new Aliased(Func::count(), 'total')])
    ->from($u)
    ->groupBy($u->status)
    ->having(gt(Func::count(), 5))
    ->all(); // list<array<string, mixed>>
```

`NullsPlacement::First` / `::Last` funciona de maneira consistente nos três dialetos (o compilador adapta automaticamente onde `NULLS LAST` não é sintaxe nativa).

## Joins e seleção parcial

```php
$p = Tables::posts();

$linhas = $db->selectFields([$u->id, $u->name, $p->title])
    ->from($u)
    ->leftJoin($p, eq($p->author_id, $u->id))
    ->all();

$linhas[0]['id'];           // coluna da tabela base
$linhas[0]['posts__title']; // coluna da tabela juntada (prefixada com {tabela}__)
```

Colunas de tabelas juntadas recebem o prefixo `{tabela}__{coluna}` para evitar colisões silenciosas de nomes homônimos como `id`. Em self-joins, use uma tabela apelidada:

```php
$vizinho = Tables::state('vizinho');
$db->selectFields([$s->id, $vizinho->id])
    ->from($s)
    ->innerJoin($vizinho, eq($vizinho->country, $s->country))
    ->all();
```

## Insert, Update e Delete

```php
use App\Models\Generated\Inserts\UsersInsert;
use function Diogodg\Neoorm\Query\eq;

// Insert simples
$db->insert($u)
    ->values(new UsersInsert(name: 'Diogo', email: 'd@x.com'))
    ->execute();

// Insert retornando a linha hidratada (RETURNING no PostgreSQL/SQLite; INSERT + SELECT no MySQL)
$novo = $db->insert($u)
    ->values(new UsersInsert(name: 'Ana', email: 'a@x.com'))
    ->returningOne();

// Update e Delete (WHERE obrigatório por padrão)
$db->update($u)->set(['phone' => '11999990000'])->where(eq($u->id, 1))->execute();
$db->delete($u)->where(eq($u->id, 1))->execute();
```

- No `*Insert`, colunas com `DEFAULT` ou auto incremento são opcionais e omitidas do SQL quando deixadas como `null` (ou `Unspecified`).
- **Segurança:** `UPDATE` e `DELETE` sem `where()` são recusados por padrão. Para alterar ou apagar toda a tabela deliberadamente, chame `->allowFullTableScan()`.

## Imutabilidade do builder

Cada cláusula retorna uma **nova instância** do builder, permitindo reutilizar consultas base sem efeitos colaterais:

```php
$ativos = $db->select()->from($u)->where(eq($u->status, 'active'));

$pagina = $ativos->limit(10)->offset(0)->all();
$total  = $ativos->count(); // $ativos permanece intacto; count() ignora limit/offset/orderBy
```

## Transações e savepoints

```php
use App\Models\Generated\Inserts\{PostsInsert, UsersInsert};
use Diogodg\Neoorm\Query\Tx;

$db->transaction(function (Tx $tx) use ($u, $p): void {
    $autor = $tx->insert($u)
        ->values(new UsersInsert(name: 'Ana', email: 'a@x.com'))
        ->returningOne();

    $tx->insert($p)
        ->values(new PostsInsert(author_id: $autor->id, title: 'Olá'))
        ->execute();
});
```

Transações aninhadas utilizam **savepoints reais**: uma falha dentro de uma transação interna desfaz apenas até o savepoint interno, permitindo que a transação externa capture a exceção e prossiga normalmente.

Tanto `Database` quanto `Tx` implementam `Diogodg\Neoorm\Query\Executor`, então repositórios e serviços podem receber `Executor` por injeção de dependência e funcionar dentro ou fora de transações.

## Inspecionando o SQL compilado

```php
$compiled = $db->select()->from($u)->where(eq($u->id, 1))->toSql();

$compiled->sql;      // SELECT "users"."id", ... FROM "users" WHERE "users"."id" = :p0
$compiled->values(); // ['p0' => 1]
```
