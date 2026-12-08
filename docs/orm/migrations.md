# Migrações

Na NeoORM, alterações de schema são **arquivos SQL versionados no Git**. Os models são comparados com o último snapshot commitado e a diferença gera um arquivo `.sql` numerado que pode ser revisado em code review antes de tocar em qualquer ambiente.

## Fluxo recomendado

```bash
# 1. Atualize os models em App/Models/ e regenere os tipos
php neof model:types

# 2. Gere a migração (não conecta ao banco)
php neof migration:generate --name=add_slug --down

# 3. Revise o SQL gerado e aplique localmente
php neof migration:up

# 4. Confira se models, snapshot e banco concordam
php neof db:check --strict
```

## Estrutura em `Migrations/`

```text
Migrations/
├── pgsql/
│   ├── 0000_initial.sql
│   ├── 0000_initial.down.sql     # opcional (gerado com --down ou escrito à mão)
│   ├── 0001_add_slug.sql
│   ├── journal.json
│   └── meta/
│       ├── 0000_snapshot.json
│       └── 0001_snapshot.json
├── mysql/                        # mesmo layout com SQL específico para MySQL
└── sqlite/                       # mesmo layout com SQL específico para SQLite 3
```

**Comite tudo sob `Migrations/`:** os arquivos `.sql`, `.down.sql`, `journal.json` e `meta/*.json` são código-fonte. O snapshot é a entrada do differ para a próxima migração.

## Gerando migrações (`migration:generate`)

```bash
# Migração padrão (recusa operações destrutivas sem confirmação)
php neof migration:generate --name=add_slug

# Gera também o script reverso {NNNN}_{tag}.down.sql
php neof migration:generate --name=add_slug --down

# Informa um rename explícito para preservar dados (tabela.antiga:nova ou tabelaAntiga:tabelaNova)
php neof migration:generate --name=rename_email --rename=users.email_address:email

# Permite DROP TABLE / DROP COLUMN após revisão consciente
php neof migration:generate --name=remove_legacy --allow-destructive

# Cria marco vazio para SQL manual / backfill
php neof migration:generate --name=backfill_status --empty

# Simula sem gravar arquivos
php neof migration:generate --name=preview --dry-run
```

`migration:generate` **nunca abre conexão com o banco** — ele compara os models contra o último snapshot JSON.

## Aplicando e revertendo (`migration:up` e `migration:down`)

```bash
# Aplicar pendentes
php neof migration:up
php neof migration:up --to=add_slug
php neof migration:up --step=1
php neof migration:up --dry-run

# Reverter aplicadas (da mais recente para a mais antiga)
php neof migration:down --step=1
php neof migration:down --to=0000_initial
php neof migration:down --to=base --dry-run
```

### Como o `migration:down` funciona

1. Se existir o arquivo `{NNNN}_{tag}.down.sql`, ele é executado diretamente.
2. Caso não exista `.down.sql`, a NeoORM calcula automaticamente o diff reverso a partir dos snapshots versionados em `meta/` (incluindo a inversão de renames gravados em `SnapshotMeta`).

> [!WARNING]
> Reverter um `DROP COLUMN` ou `DROP TABLE` recria a estrutura **vazia** — dados já removidos não voltam sem backup. Em produção, quando houver risco de perda de dados, prefira migrações corretivas para frente.

## Auditoria e CI (`migration:status` e `db:check`)

```bash
php neof model:types --check
php neof migration:status
php neof db:check --strict
```

- `migration:status` retorna código `1` se detectar arquivo ausente, checksum adulterado ou migração interrompida.
- `db:check` verifica drift nos três eixos (models ↔ snapshot ↔ banco vivo). Com `--strict`, também reprova tabelas presentes no banco que nenhum model declara.

## Atalhos de desenvolvimento (`db:push`, `db:pull` e `db:reset`)

```bash
# Converge o banco direto com os models sem criar arquivo de migração (somente dev)
php neof db:push
php neof db:push --dry-run --allow-destructive

# Lê o schema atual do banco em formato de snapshot JSON
php neof db:pull --write-to=database-snapshot.json
php neof db:pull --only-declared

# Derruba, recria e aplica todas as migrações (somente dev)
php neof db:reset --force --seed
php neof db:reset --confirm=nome_do_banco
```

Em `ENVIRONMENT=prod`, `db:push` e `db:reset` são bloqueados automaticamente.

## Atomicidade por dialeto

| Dialeto | Comportamento DDL | Em caso de falha no meio da migração |
|---|---|---|
| **PostgreSQL** | Transacional | Todo o DDL e o registro em `_neoorm_migrations` sofrem rollback juntos. |
| **SQLite 3** | Transacional | Todo o DDL e o registro sofrem rollback juntos. |
| **MySQL** | Commit implícito por statement | O runner registra `applied_index` a cada statement; rodar `migration:up` novamente retoma exatamente do statement que falhou. |
