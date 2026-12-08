# Cache, sessão, e-mail e logs

Esta página reúne os serviços de infraestrutura incluídos no Core do NeoFramework.

## Cache

`NeoFramework\Core\Cache` encapsula `Symfony\Contracts\Cache\TagAwareCacheInterface` (PSR-6 + invalidação por tags) com suporte a três adapters configurados em `Config/cache.php`:

- `filesystem` (padrão — grava em `Cache/`)
- `redis`
- `memcached`

```php
use NeoFramework\Core\Cache;
use Symfony\Contracts\Cache\ItemInterface;

$company = Cache::get('company_1', function (ItemInterface $item) use ($repo) {
    $item->expiresAfter(3600);
    $item->tag(['companies', 'company_1']);

    return $repo->find(1);
});

// Remover uma chave ou invalidar por tag
Cache::delete('company_1');
Cache::invalidateTags(['companies']);
```

Também é possível usar a API PSR-6 (`getItem()`, `save()`, `deleteItem()`, `clear()`) em uma instância de `Cache`. Cada chamada a `getItem()` despacha o evento [`CacheAccessed`](/operations/events), permitindo coletar taxa de acerto/erro sem acoplar código de métrica.

Para limpar todos os caches de runtime (templates, container, profiler e cache da aplicação):

```bash
php neof cache:clear
```

Em testes, use [`FakeCache::install()`](/operations/testing#fakes) para manter o cache 100% em memória.

## Sessão

`NeoFramework\Core\Session` gerencia cookies seguros (`Config/session.php`: `http_only`, `same_site` e `secure`), proteção contra fixação de sessão e integração automática com `RequestScopeContext` em runtimes persistentes.

```php
use NeoFramework\Core\Session;

Session::start();
Session::set('cart_id', 42);
$cartId = Session::get('cart_id');
Session::remove('cart_id');

// Ao elevar privilégio (login):
Session::regenerateId(deleteOldSession: true);
Session::regenerateCsrfToken();

// Ao encerrar sessão (logout):
Session::invalidate();
// ou Session::destroy();
```

No RoadRunner, o [`SessionBridge`](/modules/roadrunner) transpõe cookies PSR-7 para a sessão e limpa o estado ao fim de cada requisição.

## Mensagens flash (`Message`)

`NeoFramework\Core\Message` armazena mensagens temporárias na sessão entre requisições (útil no padrão Post/Redirect/Get):

```php
use NeoFramework\Core\Message;

Message::setSuccess('Cadastro salvo com sucesso.');
Message::setError('E-mail já cadastrado.');
Message::setMessage('Verifique sua caixa de entrada.');

// Leitura na próxima requisição
$errors   = Message::getError();
$success  = Message::getSuccess();
$notices  = Message::getMessage();

// Substituir erros ou limpar tudo após exibir
Message::replaceError('Erro único.');
Message::clean();
```

## E-mail (SMTP)

`NeoFramework\Core\Email` implementa `NeoFramework\Core\Mail\MailerInterface` e `ResettableInterface` sobre o PHPMailer. Configure o SMTP em `Config/mail.php` (lendo `SMTP_SERVIDOR`, `SMTP_PORT`, `SMTP_USUARIO`, `SMTP_SENHA`, `SMTP_ENCRYPTION`, `SMTP_EMAIL`, `SMTP_NOME`).

Injete `MailerInterface` via container para manter o código desacoplado e fácil de testar com `FakeMailer`:

```php
use NeoFramework\Core\Mail\MailerInterface;

final class WelcomeNotifier
{
    public function __construct(private readonly MailerInterface $mailer) {}

    public function send(string $email, string $name): bool
    {
        return $this->mailer
            ->addEmail([$email, $name])
            ->addEmailCc('auditoria@exemplo.com')
            ->send(
                assunto: 'Bem-vindo!',
                mensagem: '<p>Sua conta foi criada.</p>',
                isHtml: true,
            );
    }
}
```

Após cada chamada a `send()`, `Email` executa `reset()` em `finally`, garantindo que destinatários, cópias e remetente nunca vazem para o próximo envio em workers ou filas.

## Logging estruturado

`NeoFramework\Core\Logger` expõe um logger PSR-3 (Monolog) configurado por `Config/logging.php`:

```php
// Config/logging.php
return [
    'channel' => env('LOG_CHANNEL') ?: 'system',
    'level'   => env('LOG_LEVEL') ?: 'info',
    'format'  => env('LOG_FORMAT') ?: 'line',   // 'line' ou 'json'
    'stream'  => env('LOG_STREAM') ?: 'stderr', // 'stderr', 'stdout' ou 'file'
    'path'    => env('LOG_PATH') ?: 'Logs/system.log',
];
```

### Uso via PSR-3 ou fachada estática

```php
use NeoFramework\Core\Logger;
use Psr\Log\LoggerInterface;

// Preferencial: injeção de LoggerInterface pelo container
$this->logger->info('Pedido confirmado', ['order_id' => 123]);

// Canais dedicados (herdam handler, nível e processor de redação)
Logger::channel('payments')->warning('Tentativa recusada', ['gateway' => 'pix']);

// Atalhos estáticos
Logger::error(['event' => 'sync_failed', 'reason' => $e->getMessage()]);
```

### Contexto automático e redação de segredos

O processor do `Logger` faz duas proteções automaticamente em todos os registros:

1. **Correlação:** injeta o contexto do `RequestScope` (como `requestId` em HTTP ou `jobId`, `job` e `queue` em workers).
2. **Redação automática:** substitui valores por `[redacted]` em chaves ou padrões de texto contendo `authorization`, `cookie`, `password`, `secret`, `token`, `key` — além de qualquer campo de DTO marcado com `#[Sensitive]`.
