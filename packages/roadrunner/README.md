# NeoFramework RoadRunner

Adapter opcional do NeoFramework Core para o worker HTTP PSR-7 do RoadRunner.
Instale-o somente na aplicação que usa RoadRunner:

```bash
composer require neoframework/roadrunner
```

O Composer instala automaticamente `spiral/roadrunner-http` e `nyholm/psr7` junto com o adapter.

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

Crie `rr-worker.php`:

```php
<?php
declare(strict_types=1);

require __DIR__ . '/vendor/autoload.php';

use NeoFramework\Core\Application;
use NeoFramework\Core\Kernel;
use NeoFramework\RoadRunner\RoadRunnerWorker;
use NeoFramework\RoadRunner\SpiralPsr7WorkerAdapter;
use Nyholm\Psr7\Factory\Psr17Factory;
use Spiral\RoadRunner\Http\PSR7Worker;
use Spiral\RoadRunner\Worker;

Kernel::loadEnv();
$factory = new Psr17Factory();
$http = new PSR7Worker(Worker::create(), $factory, $factory, $factory);
$application = (new Application())->boot();

(new RoadRunnerWorker())->run(
    $application,
    new SpiralPsr7WorkerAdapter($http),
    (int) ($_ENV['MAX_REQUESTS'] ?? 0),
);
```

Use uma configuração `.rr.yaml` com `server.command: "php rr-worker.php"` e
`http.address`. O limite `MAX_REQUESTS` faz o adapter pedir o recycle do filho
ao RoadRunner depois do lote, protegendo integrações legadas que ainda retêm
memória.

O `RoadRunnerWorker` já integra o `SessionBridge`, que transpõe os cookies PSR-7
para a sessão PHP nativa, emite `Set-Cookie` (incluindo expiração no logout e flag
`Secure` em HTTPS) e limpa `$_SESSION`, `$_COOKIE` e `session_id()` ao fim de cada
requisição para impedir vazamento entre clientes.
