# NeoFramework Mailer Transports

Pacote opcional de transports HTTP de e-mail para o NeoFramework Core, com suporte a Resend, Postmark, Mailgun (US/EU), Brevo e AWS SES v2 (assinatura SigV4 nativa sem AWS SDK), além de estratégias resilientes (`FailoverMailer` e `RoundRobinMailer`).

```bash
composer require neoframework/mailer-transports
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Transports HTTP disponíveis

Todos os transports implementam `NeoFramework\Core\Mail\MailerInterface` e `NeoFramework\Core\Http\ResettableInterface`, aceitam qualquer `Psr\Http\Client\ClientInterface` (usando `GuzzleHttp\Client` por padrão) e normalizam destinatários em string (`'user@example.com'`) ou par `['user@example.com', 'Nome']`.

### Resend

```php
use NeoFramework\MailerTransports\ResendMailer;

$mailer = new ResendMailer(
    apiKey: $resendApiKey,
    fromEmail: 'noreply@example.com',
    fromName: 'Minha Aplicação',
);

$mailer
    ->addEmail(['cliente@example.com', 'Cliente'])
    ->addEmailCc('auditoria@example.com')
    ->send('Bem-vindo', '<h1>Olá!</h1>', isHtml: true);
```

### Postmark

```php
use NeoFramework\MailerTransports\PostmarkMailer;

$mailer = new PostmarkMailer(
    serverToken: $postmarkToken,
    fromEmail: 'noreply@example.com',
    fromName: 'Minha Aplicação',
    messageStream: 'outbound',
);

$mailer->addEmail('cliente@example.com')->send('Confirmação', 'Pedido confirmado.');
```

### Mailgun (US e EU)

```php
use NeoFramework\MailerTransports\MailgunMailer;

$mailer = new MailgunMailer(
    apiKey: $mailgunKey,
    domain: 'mg.example.com',
    region: 'eu', // 'us' ou 'eu'
    fromEmail: 'noreply@mg.example.com',
    fromName: 'Minha Aplicação',
);

$mailer->addEmail('cliente@example.com')->send('Fatura', '<p>Disponível.</p>', isHtml: true);
```

### Brevo

```php
use NeoFramework\MailerTransports\BrevoMailer;

$mailer = new BrevoMailer(
    apiKey: $brevoApiKey,
    fromEmail: 'noreply@example.com',
    fromName: 'Minha Aplicação',
);

$mailer->addEmail(['cliente@example.com', 'Cliente'])->send('Aviso', 'Mensagem em texto.');
```

### AWS SES v2 (`AwsSigV4Signer` nativo)

Assina requisições `POST https://email.{region}.amazonaws.com/v2/email/outbound-emails` usando HMAC-SHA256 nativo do PHP via `AwsSigV4Signer` e `ClockInterface` (compatível com `FakeClock` em testes e `X-Amz-Security-Token` para credenciais temporárias STS):

```php
use NeoFramework\MailerTransports\SesMailer;

$mailer = new SesMailer(
    accessKeyId: $awsAccessKeyId,
    secretAccessKey: $awsSecretAccessKey,
    region: 'us-east-1',
    fromEmail: 'noreply@example.com',
    fromName: 'Minha Aplicação',
    sessionToken: $awsSessionToken, // opcional
);

$mailer->addEmail('cliente@example.com')->send('Código de acesso', 'Seu código: 123456');
```

## Resiliência: `FailoverMailer` e `RoundRobinMailer`

- **`FailoverMailer`**: tenta os transports na ordem configurada até o primeiro retornar `true` sem lançar exceção, capturando `Throwable` e avançando para o próximo fallback.
- **`RoundRobinMailer`**: alterna o transport inicial a cada chamada de `send()` para distribuir carga, fazendo failover automático para os demais transports caso o transport da vez falhe.

```php
use NeoFramework\MailerTransports\FailoverMailer;
use NeoFramework\MailerTransports\RoundRobinMailer;

$failover = new FailoverMailer([$resend, $postmark, $ses]);
$failover->addEmail('cliente@example.com')->send('Recuperação de senha', 'Link...');

$balanced = new RoundRobinMailer([$resend, $mailgun, $brevo]);
$balanced->addEmail('cliente@example.com')->send('Notificação', 'Atualização.');
```

## Segurança em runtimes persistentes

Em servidores persistentes (FrankenPHP, RoadRunner, Swoole e Workerman), reutilizar a mesma instância de mailer entre requisições exigiria cuidado para não vazar `To`, `Cc`, `Bcc` ou `From` de uma requisição para outra.

Todos os mailers deste pacote implementam `ResettableInterface` e garantem a chamada a `$this->reset()` em bloco `finally` dentro de `send()`, limpando destinatários e remetente por mensagem tanto em caso de sucesso quanto de falha (`TransportException` ou erro de transporte). Em `RoundRobinMailer`, o `reset()` limpa apenas o estado da mensagem sem zerar o ponteiro de rotação.
