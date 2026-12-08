# CLI (`neof`)

O NeoFramework inclui a CLI `neof` para inspeção, geração de código, caches de produção, filas, agendamentos, OpenAPI, testes e operações de banco de dados da NeoORM.

No skeleton, execute pela raiz do projeto com `php neof <comando>`. Em instalações diretas via Composer, utilize `vendor/bin/neof <comando>`.

## Diagnóstico e inspeção

| Comando | Descrição |
|---|---|
| `about [--json]` | Exibe versão, ambiente, status dos caches e adapters ativos (sem expor segredos) |
| `doctor [--runtime] [--json]` | Verifica ambiente, permissões, extensões e segurança para runtimes persistentes |
| `config:validate` | Valida todos os arquivos em `Config/` sem gerar cache |
| `config:list [--json]` | Lista a configuração efetiva com valores sensíveis ocultados |
| `route:list` | Exibe a tabela compilada de rotas, métodos, nomes, middlewares e handlers |
| `event:list` | Lista os listeners PSR-14 registrados e informa se vieram do cache ou do arquivo-fonte |
| `policy:list [--json]` | Lista todas as abilities de autorização registradas no `PolicyRegistry` |

## Caches de produção e limpeza

| Comando | Alias | Descrição |
|---|---|---|
| `config:cache` / `config:clear` | — | Compila / remove o cache imutável de configuração |
| `route:cache` / `route:clear` | `rc` / `rcl` | Compila / remove o mapa de rotas (também detecta rotas inalcançáveis) |
| `event:cache` / `event:clear` | `ec` / `ecl` | Compila / remove o mapa ordenado de listeners |
| `dto:cache` / `dto:clear` | `dtc` / `dtcl` | Compila / remove a metadata dos DTOs alcançáveis pelas rotas |
| `cache:clear` | — | Limpa caches de runtime (templates, container, profiler e cache da aplicação) |

## Geração de código (`make:*`)

Todos os geradores aceitam caminhos aninhados com `/` (ex.: `Admin/Products`), `--force` para sobrescrever e `--json` para automação:

| Comando | Diretório gerado |
|---|---|
| `make:controller <Nome>` | `App/Controllers/` |
| `make:middleware <Nome>` | `App/Middleware/` |
| `make:request <Nome>` | `App/Requests/` |
| `make:policy <Nome>` | `App/Policies/` |
| `make:job <Nome>` | `App/Jobs/` |
| `make:command <Nome>` | `App/Commands/` |
| `make:test <Nome>` | `Tests/` |
| `stubs:publish` | Copia os stubs padrão para `resources/stubs/` para customização |

## Banco de dados e migrações (NeoORM)

| Comando | Alias | Escopo |
|---|---|---|
| `model:types [--check] [--dry-run]` | `mt` | Gera `Tables`, `*Table`, `*Row`, `*Insert` e enums em `Generated/` (sem banco) |
| `migration:generate [--name=x] [--empty] [--down] [--rename=a:b] [--allow-destructive] [--dry-run]` | `mg` | Gera `.sql` (+ `.down.sql`), snapshot e journal a partir dos models (sem banco) |
| `migration:up [--to=tag] [--step=n] [--dry-run]` | `mu` | Aplica migrações pendentes no banco |
| `migration:down [--to=tag\|base] [--step=n] [--dry-run]` | `md` | Reverte migrações aplicadas via `.down.sql` ou snapshots |
| `migration:status` | `ms` | Exibe migrações aplicadas, pendentes e inconsistências |
| `db:check [--strict]` | `dc` | Verifica drift entre models, snapshot e banco vivo (**gate de CI**) |
| `db:push [--dry-run] [--allow-destructive]` | `dp` | Converge o banco diretamente com os models sem gerar arquivo (apenas dev) |
| `db:pull [--write-to=x] [--only-declared]` | `dl` | Introspecção do banco vivo em formato de snapshot JSON |
| `db:seed [--tables=a,b]` | `ds` | Executa seeders de `PATH_SEEDS` em ordem topológica de FKs dentro de transação |
| `db:reset [--force] [--seed] [--confirm=nome]` | `dr` | Derruba, recria e aplica todas as migrações (apenas dev) |

## Filas, agendamentos, autenticação, OpenAPI, Vite e testes

| Comando | Alias | Descrição |
|---|---|---|
| `queue:work [fila]` | `qw` | Inicia worker para processar jobs da fila |
| `queue:show [fila]` | `qs` | Lista jobs presentes na fila |
| `queue:clear [fila]` | `qc` | Remove todos os jobs da fila |
| `schedule:run` | `sr` | Executa as tarefas vencidas de `schedule.php` |
| `schedule:work` | `sw` | Mantém o agendador rodando em loop contínuo |
| `auth:token <identity> [--expires N] [--scope s]` | — | Emite token opaco no `TokenRepositoryInterface` configurado |
| `openapi:export [--output] [--prefix] [--title] [--api-version] [--server]` | `oa` | Exporta a especificação OpenAPI 3.1.0 em JSON |
| `vite:dev` | `vd` | Inicia o servidor de desenvolvimento do Vite com HMR |
| `build` | `bu` | Compila assets de `resources/` em `public/build/` via Vite |
| `test` | `te` | Wrapper para executar a suíte PHPUnit da aplicação |

## Códigos de saída (`ExitCode`)

Os comandos de banco/migração seguem um contrato explícito de códigos de saída para scripts e pipelines de CI:

| Código | Significado |
|---|---|
| `0` | Sucesso |
| `1` | Falha ou drift detectado |
| `2` | Nenhuma ação executada porque é necessária uma decisão explícita (ex.: rename ambíguo ou operação destrutiva sem `--allow-destructive`) |

## Criando comandos customizados

Crie uma classe em `App/Commands/` (ou rode `php neof make:command SyncCatalog`) estendendo `Ahc\Cli\Input\Command`. Todos os arquivos sob `App/Commands/` são descobertos automaticamente pela CLI:

```php
<?php
declare(strict_types=1);

namespace App\Commands;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Color;

final class SyncCatalog extends Command
{
    public const ALIAS = 'sc';

    public function __construct()
    {
        parent::__construct('catalog:sync', 'Sincroniza o catálogo de produtos');

        $this->version('1.0')
             ->option('-d --dry-run', 'Simula a sincronização sem gravar alterações');
    }

    public function execute(?bool $dryRun = false): int
    {
        $color = new Color();
        echo $color->green($dryRun ? 'Simulação concluída.' : 'Catálogo sincronizado.') . PHP_EOL;

        return 0;
    }
}
```
