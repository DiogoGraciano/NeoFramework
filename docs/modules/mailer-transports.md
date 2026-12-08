# Transportes HTTP de E-mail

O módulo `NeoFramework\MailerTransports` fornece adapters HTTP PSR-18 de `NeoFramework\Core\Mail\MailerInterface` para **Resend**, **Postmark**, **Mailgun**, **Brevo** e **AWS SES v2** (com assinatura SigV4 nativa, sem AWS SDK), além de estratégias compostas de resiliência (`FailoverMailer` e `RoundRobinMailer`).

## Instalação

```bash
composer require neoframework/mailer-transports
```

O pacote instala `guzzlehttp/guzzle`, `guzzlehttp/psr7` e as interfaces PSR-18 / PSR-7 necessárias. Todos os transports aceitam um `Psr\Http\Client\ClientInterface` customizado (ou instanciam `GuzzleHttp\Client` por padrão).

## Transports HTTP disponíveis

Todos os transports herdam de `AbstractHttpMailer`, implementam `MailerInterface` e `ResettableInterface`, protegem contra injeção de headers (`\r`, `\n`, `\0`) via `MailRecipient` e aceitam destinatários como string (`'user@example.com'`), par `['user@example.com', 'Nome']`, array `['email' => ..., 'name' => ...]` ou `MailRecipient`.

### Resend

```php
<?php
declare(strict_types=1);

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

### Mailgun (regiões US e EU)

```php
use NeoFramework\MailerTransports\MailgunMailer;

$mailer = new MailgunMailer(
    apiKey: $mailgunKey,
    domain: 'mg.example.com',
    region: 'eu', // 'us' (padrão) ou 'eu'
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

### AWS SES v2 (`SesMailer` e `AwsSigV4Signer`)

`SesMailer` envia para `https://email.{region}.amazonaws.com/v2/email/outbound-emails` assinando cada requisição com HMAC-SHA256 nativo por meio de `AwsSigV4Signer` — sem exigir o AWS SDK:

```php
use NeoFramework\MailerTransports\SesMailer;

$mailer = new SesMailer(
    accessKeyId: $awsAccessKeyId,
    secretAccessKey: $awsSecretAccessKey,
    region: 'us-east-1',
    fromEmail: 'noreply@example.com',
    fromName: 'Minha Aplicação',
    sessionToken: $awsSessionToken, // opcional, para credenciais temporárias STS
);

$mailer->addEmail('cliente@example.com')->send('Código de acesso', 'Seu código: 123456');
```

## Resiliência: `FailoverMailer` e `RoundRobinMailer`

Os transports compostos herdam de `AbstractCompositeMailer` e aceitam qualquer `iterable<MailerInterface>`:

- **`FailoverMailer`:** tenta os transports na ordem configurada até que o primeiro retorne `true` sem lançar exceção, capturando `Throwable` e avançando para o próximo fallback.
- **`RoundRobinMailer`:** alterna o transport inicial a cada chamada de `send()` para distribuir carga, fazendo failover automático para os demais caso o transport da vez falhe.

```php
<?php
declare(strict_types=1);

use NeoFramework\MailerTransports\{FailoverMailer, RoundRobinMailer};

$failover = new FailoverMailer([$resend, $postmark, $ses]);
$failover->addEmail('cliente@example.com')->send('Recuperação de senha', 'Link...');

$balanced = new RoundRobinMailer([$resend, $mailgun, $brevo]);
$balanced->addEmail('cliente@example.com')->send('Notificação', 'Atualização.');
```

## Tratamento de erros e container

Em respostas HTTP fora da faixa `2xx` ou falhas de transporte, os mailers lançam `NeoFramework\MailerTransports\TransportException` (que expõe `$statusCode`, `$provider` e `$responseBody`).

Registre o mailer escolhido em `Config/container.php` sob `NeoFramework\Core\Mail\MailerInterface` para que controllers, serviços e [`MailChannel`](/modules/notifications) o utilizem automaticamente.

> [!NOTE]
> Em runtimes persistentes (FrankenPHP, RoadRunner, Swoole e Workerman), todos os mailers deste pacote implementam `ResettableInterface` e executam `$this->reset()` em bloco `finally` dentro de `send()`, garantindo que `To`, `Cc`, `Bcc` e `From` nunca vazem entre requisições — mesmo em falhas. Em `RoundRobinMailer`, `reset()` preserva o ponteiro de rotação.

Veja também [Cache, sessão, e-mail e logs](/guide/services#e-mail-smtp) e [Runtimes persistentes](/operations/runtimes).
