# Referência da NeoORM

## Variáveis de ambiente

| Chave | Padrão | Descrição |
|---|---|---|
| `DRIVER` | — | `pgsql`, `mysql` ou `sqlite` (obrigatório) |
| `DBHOST` | — | Host do servidor (ignorado no `sqlite`) |
| `DBPORT` | — | Porta do servidor (ignorado no `sqlite`) |
| `DBNAME` | — | Nome do banco (ou caminho `.sqlite` / `:memory:` no `sqlite`) |
| `DBUSER`, `DBPASSWORD` | — | Credenciais de acesso (ignoradas no `sqlite`) |
| `DBCHARSET` | `utf8mb4` | Charset da conexão MySQL |
| `DBSCHEMA` | `public` | Schema padrão do PostgreSQL |
| `PATH_MODEL` | `./App/Models` | Diretório recursivo de models |
| `MODEL_NAMESPACE` | `App\Models` | Namespace base dos models |
| `PATH_GENERATED` | `{PATH_MODEL}/Generated` | Diretório de saída do codegen |
| `GENERATED_NAMESPACE` | `{MODEL_NAMESPACE}\Generated` | Namespace do código gerado |
| `PATH_SEEDS` | `./App/Seeders` | Diretório dos seeders |
| `SEEDER_NAMESPACE` | `App\Seeders` | Namespace dos seeders |
| `PATH_MIGRATIONS` | `./Migrations` | Diretório raiz das migrações por dialeto |
| `MIGRATIONS_TABLE` | `_neoorm_migrations` | Tabela de controle de migrações aplicadas |
| `MIGRATIONS_STRICT` | `true` | Exige confirmação explícita para operações destrutivas |
| `ENVIRONMENT` | `dev` | `prod` bloqueia `db:push` e `db:reset` |
| `NEOORM_ROOT` | detectado | Fixa a raiz do projeto manualmente quando necessário |

Precedência: `$_ENV` → `$_SERVER` → `.env`. Caminhos relativos são resolvidos a partir da raiz do projeto (`composer.json`), independentemente do diretório atual do terminal.

## Mapeamento de tipos SQL → PHP

| Tipo SQL | Tipo PHP na leitura | Observação |
|---|---|---|
| Inteiros (`INT`, `BIGINT`, ...) | `int` | — |
| `FLOAT`, `DOUBLE` | `float` | — |
| `DECIMAL` | `string` (`numeric-string`) | Preserva precisão monetária exata |
| `BOOLEAN` | `bool` | Normalizado entre `pdo_pgsql`, `mysqlnd` e `pdo_sqlite` |
| Texto (`VARCHAR`, `TEXT`, `CHAR`) | `string` | `CHAR` recebe `rtrim` para paridade entre dialetos |
| `DATE`, `DATETIME`, `TIMESTAMP`, `TIMESTAMPTZ` | `DateTimeImmutable` | Datas/horas normalizadas em UTC |
| `TIME` | `string` | Preserva durações no MySQL (±838h) sem corromper |
| `JSON`, `JSONB` | `mixed` | Decodificado (aceita objetos, arrays, escalares e `null`) |
| `UUID`, binários (`BLOB`, `BYTEA`) | `string` | Streams `bytea` do PostgreSQL são drenados automaticamente |
| `ENUM` | BackedEnum PHP gerado | Gerado em `Generated/Enums/` |

A sessão de banco é fixada em UTC (`SET time_zone = '+00:00'` no MySQL / `SET TIME ZONE 'UTC'` no PostgreSQL).

## Comandos da CLI (`neof` e `neoorm`)

Todos os comandos abaixo podem ser executados com `php neof <comando>` (ou `vendor/bin/neoorm <comando>`):

| Comando (`neof`) | Comando (`neoorm`) | Opções principais |
|---|---|---|
| `model:types` | `generate:types` | `--check`, `--dry-run` |
| `migration:generate` | `migration:generate` | `--name`, `--empty`, `--down`, `--rename`, `--allow-destructive`, `--dry-run` |
| `migration:up` | `migration:up` | `--to`, `--step`, `--dry-run` |
| `migration:down` | `migration:down` | `--to`, `--step`, `--dry-run` |
| `migration:status` | `migration:status` | — |
| `db:check` | `db:check` | `--strict` |
| `db:push` | `db:push` | `--dry-run`, `--allow-destructive` |
| `db:pull` | `db:pull` | `--write-to`, `--only-declared` |
| `db:seed` | `db:seed` | `--tables=a,b` |
| `db:reset` | `db:reset` | `--force`, `--seed`, `--confirm=nome` |

## Contratos de segurança

- Todos os valores em condições são vinculados via prepared statements (inclusive os argumentos passados a `sql()`).
- Identificadores de tabelas e colunas são validados na construção da consulta.
- `eq($col, null)` e `ne($col, null)` falham cedo para impedir comparações inválidas `= NULL`.
- `UPDATE` e `DELETE` exigem `where()`, salvo chamada explícita a `allowFullTableScan()`.
- Builders são imutáveis e transações aninhadas usam savepoints.
