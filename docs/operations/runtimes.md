# Runtimes persistentes

O `NeoFramework\Core\Application` oferece o mesmo ciclo para PHP-FPM e workers persistentes: chame `boot()` uma única vez e processe cada requisição via `handle()`. O `HttpKernel` descarta o `RequestScope` em `finally`, e o `Application` executa `reset()` em todos os serviços registrados que implementam `ResettableInterface`.

```php
$application = new Application(
    resettables: ['client' => $statefulClient], // implementa ResettableInterface
);
$application->boot();
```

Declare serviços compartilhados com estado em `Config/runtime.php` e valide antes do deploy com `php neof doctor --runtime`:

```php
// Config/runtime.php
return [
    'stateful_services' => [
        App\Client\StatefulApiClient::class,
    ],
];
```

`doctor --runtime` verifica versão do PHP, permissões de escrita em logs/cache e recusa qualquer serviço listado em `stateful_services` que não implemente `ResettableInterface`.

## FrankenPHP

Crie `public/index.php` em modo worker:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/../vendor/autoload.php';

use NeoFramework\Core\Application;
use NeoFramework\Core\Kernel;
use NeoFramework\Core\Runtime\FrankenPhpWorker;
use NeoFramework\Core\Support\ProjectRoot;

ProjectRoot::set(dirname(__DIR__));
Kernel::loadEnv();

(new FrankenPhpWorker((new Application())->boot()))
    ->run((int) ($_SERVER['MAX_REQUESTS'] ?? 0));
```

`Caddyfile`:

```nginx
{
	frankenphp {
		worker {
			file /app/public/index.php
		}
	}
}

:8080 {
	root /app/public
	php_server
}
```

O adapter coleta ciclos de memória, isola exceções por requisição, abre e fecha a sessão a cada callback e respeita `MAX_REQUESTS` para reciclagem controlada.

## RoadRunner

O adapter `NeoFramework\RoadRunner\RoadRunnerWorker` já faz parte de `neoframework/neoframework` e exige apenas as dependências do RoadRunner (`spiral/roadrunner-http` e `nyholm/psr7`).

Ele integra automaticamente o `SessionBridge` para transpor cookies PSR-7 para a sessão PHP e limpar `$_SESSION`, `$_COOKIE` e `session_id()` ao final de cada requisição. Veja o guia completo em [Módulo RoadRunner](/modules/roadrunner).

## Swoole

O Core inclui `NeoFramework\Core\Runtime\SwooleWorker`, e `RequestScopeContext` isola o escopo por ID de corrotina quando a extensão está ativa.

Por padrão, o worker opera de forma **sequencial** (`worker_num=1`, `enable_coroutine=false`) para proteger integrações que ainda utilizam `$_SESSION`, `$_COOKIE` e headers globais. Habilite corrotinas concorrentes somente após garantir que nenhuma dependência da aplicação compartilha superglobais entre requisições.

## Regras para código seguro em workers

- Não armazene estado específico de requisição em propriedades estáticas, variáveis globais ou `$_ENV`.
- Registre serviços stateful no `Application` / `Config/runtime.php` implementando `ResettableInterface::reset()`.
- Evite bibliotecas que assumam que conexões abertas, transações pendentes ou buffers de saída serão descartados ao fim de cada script PHP.
- Use `store = 'redis'` em `Config/rate_limit.php` e `driver = 'redis'` em `Config/queue.php` quando houver múltiplos workers em paralelo.
