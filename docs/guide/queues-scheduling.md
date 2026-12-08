# Filas e agendamentos

Filas retiram trabalho lento da resposta HTTP; agendamentos executam tarefas recorrentes. Ambos mantêm requisições curtas, previsíveis e observáveis.

## Criando e despachando Jobs

Gere uma classe de job em `App/Jobs/` pela CLI:

```bash
php neof make:job SendReceipt
```

Um job herda de `NeoFramework\Core\Abstract\Job` e implementa `handle()`:

```php
<?php
declare(strict_types=1);

namespace App\Jobs;

use NeoFramework\Core\Abstract\Job;

final class SendReceipt extends Job
{
    public function __construct(private readonly int $orderId = 0) {}

    public function handle(): void
    {
        // Recarregue o estado atual a partir de $this->orderId
    }
}
```

Despache de forma imediata ou agendada para o futuro:

```php
use App\Jobs\SendReceipt;

// Enfileirar para execução imediata na fila padrão ('default')
SendReceipt::dispatch(['orderId' => 42]);

// Enfileirar em uma fila nomeada
SendReceipt::dispatch(['orderId' => 42], queue: 'emails');

// Agendar para rodar depois
SendReceipt::later(new \DateTime('+10 minutes'), ['orderId' => 42], queue: 'emails');
```

> [!TIP]
> Nunca passe conexões PDO, objetos PSR-7 ou entidades carregadas como argumentos de um job. Serialize apenas identificadores simples e recarregue os dados dentro do worker.

## Configuração e drivers de fila

Configure o driver em `Config/queue.php`:

- **`files`** (padrão): ideal para desenvolvimento e ambientes simples sem dependência externa.
- **`redis`**: recomendado em produção e quando múltiplos workers disputam jobs concorrentemente.

A configuração inclui `default_ttl` e `lock_ttl` para evitar que um worker interrompido prenda uma tarefa indefinidamente.

## Executando workers

Um worker roda em processo separado do servidor web:

```bash
# Processar a fila padrão
php neof queue:work default

# Inspecionar jobs pendentes na fila
php neof queue:show default

# Limpar uma fila
php neof queue:clear default
```

Em produção, gerencie o worker com Supervisor, systemd, Docker ou Kubernetes e reinicie o processo a cada novo deploy.

## Agendador (`Scheduler`)

Declare as tarefas recorrentes em `schedule.php` na raiz do projeto:

```php
<?php
declare(strict_types=1);

use App\Jobs\CleanupExpiredTokens;
use NeoFramework\Core\Scheduler;

Scheduler::call(static function (): void {
    CleanupExpiredTokens::dispatch();
})->everyMinute();
```

Execute via cron do sistema a cada minuto:

```text
* * * * * cd /caminho/do/projeto && php neof schedule:run >> /dev/null 2>&1
```

Ou mantenha um processo dedicado em execução contínua:

```bash
php neof schedule:work
```

## Escopo, eventos e testes

Cada job executado por `queue:work` roda dentro de um `JobScope` isolado (limpo ao final do job) que injeta `jobId`, `job` e `queue` no contexto do `Logger` e habilita o despacho de eventos PSR-14:

- `JobProcessing` — após adquirir o lock, antes de rodar `handle()`.
- `JobProcessed` — ao concluir sem exceção (carrega `durationMs`).
- `JobFailed` — ao lançar exceção (carrega `willRetry` para diferenciar falhas transitórias de falhas definitivas).

Consulte [Eventos](/operations/events) para o catálogo completo e [Testes](/operations/testing#fakes) para validar filas em memória com `FakeQueue`.
