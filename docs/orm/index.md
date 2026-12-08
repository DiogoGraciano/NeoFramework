# NeoORM

A **NeoORM** é o data mapper oficial do NeoFramework para **PostgreSQL**, **MySQL** e **SQLite 3**, com schema declarado em código, geração de tipos para IDE e PHPStan, query builder imutável e migrações SQL versionadas com suporte a `migration:up` e `migration:down`.

```php
use App\Models\Generated\Tables;
use Diogodg\Neoorm\Query\Database;
use function Diogodg\Neoorm\Query\{desc, gt};

$db = Database::fromConfig();
$u  = Tables::users();

$adultos = $db->select()->from($u)
    ->where(gt($u->age, 18))
    ->orderBy(desc($u->created_at))
    ->limit(10)
    ->all(); // list<UsersRow>
```

`$adultos[0]->created_at` chega como `DateTimeImmutable`, `->active` como `bool` e `->balance` como `numeric-string` em todos os bancos suportados. A IDE completa os nomes das colunas e o PHPStan detecta qualquer erro de digitação antes de rodar o código.

## Modelo mental

A NeoORM separa responsabilidades em quatro peças claras:

| Peça | Responsabilidade | Quem escreve |
|---|---|---|
| **Model** | Descreve o schema da tabela (colunas, índices, FKs, constraints) | Você |
| **Seeder** | Popula dados iniciais de forma idempotente | Você |
| **`Generated/`** | Referências de tabela, `Row` readonly, payloads `Insert` e enums | CLI (`model:types` / `generate:types`) |
| **`Database` / `Tx`** | Compila e executa consultas e transações com savepoints | Você usa |

Um model **não** abre conexão, **não** executa DDL e **não** representa uma linha de resultado. Descrever uma tabela é uma operação 100% em memória.

## Configuração rápida

A NeoORM pode ser instalada isoladamente com `composer require neoframework/orm` ou já vem incluída como dependência de `neoframework/core` (e `neoframework/neoframework`). Configure a conexão no `.env` na raiz do projeto:

```dotenv
# Dialeto: pgsql, mysql ou sqlite
DRIVER=pgsql
DBHOST=localhost
DBPORT=5432
DBNAME=app           # No sqlite: caminho do arquivo (.sqlite) ou :memory:
DBCHARSET=utf8mb4    # MySQL
DBSCHEMA=public      # PostgreSQL
DBUSER=postgres
DBPASSWORD=postgres
ENVIRONMENT=dev      # 'prod' bloqueia db:push e db:reset
```

No layout padrão do NeoFramework, nenhuma variável de caminho adicional é necessária:

```text
App/Models/            # Models (App\Models)
App/Models/Generated/  # Código gerado (App\Models\Generated)
App/Seeders/           # Seeders (App\Seeders)
Migrations/            # Arquivos .sql, journal.json e meta/ por dialeto
```

## Primeiros passos

```bash
# 1. Gere os tipos a partir dos seus models (sem precisar de banco)
php neof model:types

# 2. Gere a migração SQL inicial (com arquivo .down.sql opcional)
php neof migration:generate --name=initial --down

# 3. Aplique no banco e valide convergência
php neof migration:up
php neof db:check --strict
```

> [!TIP]
> Os comandos da NeoORM funcionam tanto via `php neof` (no projeto NeoFramework) quanto via `vendor/bin/neoorm` (usando `generate:types` no lugar de `model:types`).

## Próximas páginas

- [Schema, tipos gerados e seeders](/orm/schema)
- [Consultas tipadas e transações](/orm/queries)
- [Migrações versionadas e rollback](/orm/migrations)
- [Referência da NeoORM](/orm/reference)
