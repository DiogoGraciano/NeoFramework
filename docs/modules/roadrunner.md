# RoadRunner

O módulo `NeoFramework\RoadRunner` conecta o ciclo `Application::boot()` / `handle()` ao worker HTTP PSR-7 do [RoadRunner](https://roadrunner.dev/), incluindo ponte segura de sessão (`SessionBridge`).

## Instalação

```bash
composer require neoframework/roadrunner
```

O pacote instala automaticamente `spiral/roadrunner-http` e `nyholm/psr7` junto com o adapter.

## Criando o worker (`rr-worker.php`)

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use NeoFramework\Core\Application;
use NeoFramework\Core\Kernel;
use NeoFramework\Core\Support\ProjectRoot;
use NeoFramework\RoadRunner\RoadRunnerWorker;
use NeoFramework\RoadRunner\SpiralPsr7WorkerAdapter;
use Nyholm\Psr7\Factory\Psr17Factory;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

ProjectRoot::set(__DIR__);
Kernel::loadEnv();

$factory = new Psr17Factory();
$psr7Worker = new PSR7Worker(Worker::create(), $factory, $factory, $factory);
$application = (new Application())->boot();

(new RoadRunnerWorker())->run(
    $application,
    new SpiralPsr7WorkerAdapter($psr7Worker),
    (int) ($_ENV['MAX_REQUESTS'] ?? 0),
);
```

Configure `.rr.yaml` apontando `server.command: "php rr-worker.php"` e `http.address`.

## Isolamento de sessão (`SessionBridge`)

Diferente do PHP-FPM, o RoadRunner não popula `$_COOKIE` nem captura `Set-Cookie` emitido por `session_start()` automaticamente. O `RoadRunnerWorker` já integra o `SessionBridge`, que:

1. Valida o formato do cookie de sessão vindo do request PSR-7 (rejeitando IDs arbitrários contra session fixation).
2. Popula e persiste a sessão PHP durante o processamento do request.
3. Emite o header `Set-Cookie` na resposta PSR-7 (incluindo expiração no logout e flag `Secure` em HTTPS).
4. Limpa `$_SESSION`, `$_COOKIE` e zera `session_id()` em `finally` ao término de cada requisição, impedindo qualquer vazamento entre clientes.

Use `MAX_REQUESTS` para reciclar workers periodicamente e rode `php neof doctor --runtime` no pipeline de deploy. Veja também [Runtimes persistentes](/operations/runtimes).
