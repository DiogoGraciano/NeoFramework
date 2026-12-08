<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports\Tests;

use GuzzleHttp\Psr7\Response;
use InvalidArgumentException;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Core\Mail\MailerInterface;
use NeoFramework\Core\Testing\FakeClock;
use NeoFramework\MailerTransports\AwsSigV4Signer;
use NeoFramework\MailerTransports\BrevoMailer;
use NeoFramework\MailerTransports\MailgunMailer;
use NeoFramework\MailerTransports\MailRecipient;
use NeoFramework\MailerTransports\PostmarkMailer;
use NeoFramework\MailerTransports\ResendMailer;
use NeoFramework\MailerTransports\SesMailer;
use NeoFramework\MailerTransports\TransportException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Http\Client\ClientExceptionInterface;
use Psr\Http\Client\ClientInterface;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;
use RuntimeException;
use Throwable;

final class SpyHttpClient implements ClientInterface
{
    /** @var list<ResponseInterface|Throwable> */
    private array $responses;

    /** @var list<RequestInterface> */
    public array $requests = [];

    /**
     * @param list<ResponseInterface|Throwable> $responses
     */
    public function __construct(array $responses = [])
    {
        $this->responses = $responses;
    }

    public function sendRequest(RequestInterface $request): ResponseInterface
    {
        $this->requests[] = $request;

        if ($this->responses === []) {
            return new Response(200, ['Content-Type' => 'application/json'], '{"ok":true}');
        }

        $next = array_shift($this->responses);
        if ($next instanceof Throwable) {
            throw $next;
        }

        return $next;
    }
}

final class FakePsr18Exception extends RuntimeException implements ClientExceptionInterface {}

final class HttpMailersTest extends TestCase
{
    public function testResendMailerFormatsJsonPayloadAndHeaders(): void
    {
        $client = new SpyHttpClient([new Response(200, [], '{"id":"re_123"}')]);
        $mailer = new ResendMailer('re_secret_key', 'noreply@example.com', 'NeoApp', $client);

        self::assertInstanceOf(MailerInterface::class, $mailer);
        self::assertInstanceOf(ResettableInterface::class, $mailer);

        $sent = $mailer
            ->addEmail('plain@example.com', ['named@example.com', 'Alice'])
            ->addEmailCc(['cc@example.com', 'Bob'])
            ->addEmailBcc('bcc@example.com')
            ->send('Boas-vindas', '<h1>Olá</h1>', true);

        self::assertTrue($sent);
        self::assertCount(1, $client->requests);

        $request = $client->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.resend.com/emails', (string) $request->getUri());
        self::assertSame('Bearer re_secret_key', $request->getHeaderLine('Authorization'));
        self::assertSame('application/json', $request->getHeaderLine('Content-Type'));

        $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'from' => 'NeoApp <noreply@example.com>',
            'to' => ['plain@example.com', 'Alice <named@example.com>'],
            'subject' => 'Boas-vindas',
            'html' => '<h1>Olá</h1>',
            'cc' => ['Bob <cc@example.com>'],
            'bcc' => ['bcc@example.com'],
        ], $payload);
    }

    public function testPostmarkMailerFormatsHeadersAndMessageStream(): void
    {
        $client = new SpyHttpClient([new Response(200, [], '{"MessageID":"pm_123"}')]);
        $mailer = new PostmarkMailer('pm_token', 'sender@example.com', '', $client, 'outbound');

        $sent = $mailer
            ->addEmail(['alice@example.com', 'Alice'], 'bob@example.com')
            ->addEmailCc('cc@example.com')
            ->addEmailBcc(['bcc@example.com', 'Audit'])
            ->send('Aviso', 'Corpo texto', false);

        self::assertTrue($sent);
        self::assertCount(1, $client->requests);

        $request = $client->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.postmarkapp.com/email', (string) $request->getUri());
        self::assertSame('pm_token', $request->getHeaderLine('X-Postmark-Server-Token'));

        $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'From' => 'sender@example.com',
            'To' => 'Alice <alice@example.com>, bob@example.com',
            'Subject' => 'Aviso',
            'TextBody' => 'Corpo texto',
            'Cc' => 'cc@example.com',
            'Bcc' => 'Audit <bcc@example.com>',
            'MessageStream' => 'outbound',
        ], $payload);
    }

    #[DataProvider('mailgunRegionProvider')]
    public function testMailgunMailerSupportsUsAndEuRegions(string $region, string $expectedUrl): void
    {
        $client = new SpyHttpClient([new Response(200, [], '{"id":"mg_123"}')]);
        $mailer = new MailgunMailer('key-secret', 'mg.example.com', $region, 'noreply@mg.example.com', 'Mailgun App', $client);

        $sent = $mailer
            ->addEmail(['user@example.com', 'User'])
            ->addEmailCc('cc@example.com')
            ->addEmailBcc('bcc@example.com')
            ->send('Fatura', '<p>Pago</p>', true);

        self::assertTrue($sent);
        self::assertCount(1, $client->requests);

        $request = $client->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame($expectedUrl, (string) $request->getUri());
        self::assertSame('Basic ' . base64_encode('api:key-secret'), $request->getHeaderLine('Authorization'));
        self::assertSame('application/x-www-form-urlencoded', $request->getHeaderLine('Content-Type'));

        $fields = [];
        parse_str((string) $request->getBody(), $fields);
        self::assertSame([
            'from' => 'Mailgun App <noreply@mg.example.com>',
            'to' => 'User <user@example.com>',
            'subject' => 'Fatura',
            'html' => '<p>Pago</p>',
            'cc' => 'cc@example.com',
            'bcc' => 'bcc@example.com',
        ], $fields);
    }

    /**
     * @return iterable<string,array{0:string,1:string}>
     */
    public static function mailgunRegionProvider(): iterable
    {
        yield 'us' => ['us', 'https://api.mailgun.net/v3/mg.example.com/messages'];
        yield 'eu' => ['EU', 'https://api.eu.mailgun.net/v3/mg.example.com/messages'];
    }

    public function testBrevoMailerFormatsStructuredPartiesAndApiKey(): void
    {
        $client = new SpyHttpClient([new Response(201, [], '{"messageId":"br_123"}')]);
        $mailer = new BrevoMailer('xkeysib-123', 'noreply@example.com', 'Brevo Sender', $client);

        $sent = $mailer
            ->addEmail('plain@example.com', ['named@example.com', 'Maria'])
            ->addEmailCc(['cc@example.com', 'Carlos'])
            ->addEmailBcc('bcc@example.com')
            ->send('Confirmação', 'Texto simples', false);

        self::assertTrue($sent);
        self::assertCount(1, $client->requests);

        $request = $client->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://api.brevo.com/v3/smtp/email', (string) $request->getUri());
        self::assertSame('xkeysib-123', $request->getHeaderLine('api-key'));

        $payload = json_decode((string) $request->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'sender' => ['email' => 'noreply@example.com', 'name' => 'Brevo Sender'],
            'to' => [
                ['email' => 'plain@example.com'],
                ['email' => 'named@example.com', 'name' => 'Maria'],
            ],
            'subject' => 'Confirmação',
            'textContent' => 'Texto simples',
            'cc' => [
                ['email' => 'cc@example.com', 'name' => 'Carlos'],
            ],
            'bcc' => [
                ['email' => 'bcc@example.com'],
            ],
        ], $payload);
    }

    public function testSesMailerBuildsDeterministicSigV4SignatureAndV2Payload(): void
    {
        $clock = new FakeClock(1_700_000_000); // 2023-11-14T22:13:20Z
        $client = new SpyHttpClient([new Response(200, [], '{"MessageId":"ses_123"}')]);
        $mailer = new SesMailer(
            accessKeyId: 'AKIAIOSFODNN7EXAMPLE',
            secretAccessKey: 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            region: 'us-east-1',
            fromEmail: 'sender@example.com',
            fromName: 'SES App',
            httpClient: $client,
            clock: $clock,
            sessionToken: 'FwoGZXIvYXdzEBYaDToken',
        );

        $sent = $mailer
            ->addEmail(['dest@example.com', 'Destino'])
            ->addEmailCc('cc@example.com')
            ->addEmailBcc('bcc@example.com')
            ->send('SES Subject', '<p>SES Body</p>', true);

        self::assertTrue($sent);
        self::assertCount(1, $client->requests);

        $request = $client->requests[0];
        self::assertSame('POST', $request->getMethod());
        self::assertSame('https://email.us-east-1.amazonaws.com/v2/email/outbound-emails', (string) $request->getUri());
        self::assertSame('20231114T221320Z', $request->getHeaderLine('X-Amz-Date'));
        self::assertSame('FwoGZXIvYXdzEBYaDToken', $request->getHeaderLine('X-Amz-Security-Token'));

        $rawBody = (string) $request->getBody();
        $expectedBodyHash = hash('sha256', $rawBody);
        self::assertSame($expectedBodyHash, $request->getHeaderLine('X-Amz-Content-Sha256'));

        $decoded = json_decode($rawBody, true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([
            'FromEmailAddress' => 'SES App <sender@example.com>',
            'Destination' => [
                'ToAddresses' => ['Destino <dest@example.com>'],
                'CcAddresses' => ['cc@example.com'],
                'BccAddresses' => ['bcc@example.com'],
            ],
            'Content' => [
                'Simple' => [
                    'Subject' => [
                        'Data' => 'SES Subject',
                        'Charset' => 'UTF-8',
                    ],
                    'Body' => [
                        'Html' => [
                            'Data' => '<p>SES Body</p>',
                            'Charset' => 'UTF-8',
                        ],
                    ],
                ],
            ],
        ], $decoded);

        $signer = new AwsSigV4Signer(
            accessKeyId: 'AKIAIOSFODNN7EXAMPLE',
            secretAccessKey: 'wJalrXUtnFEMI/K7MDENG/bPxRfiCYEXAMPLEKEY',
            region: 'us-east-1',
            service: 'ses',
            sessionToken: 'FwoGZXIvYXdzEBYaDToken',
            clock: new FakeClock(1_700_000_000),
        );
        $expectedHeaders = $signer->sign('POST', 'https://email.us-east-1.amazonaws.com/v2/email/outbound-emails', $rawBody);

        self::assertSame($expectedHeaders['Authorization'], $request->getHeaderLine('Authorization'));
        self::assertStringStartsWith(
            'AWS4-HMAC-SHA256 Credential=AKIAIOSFODNN7EXAMPLE/20231114/us-east-1/ses/aws4_request, SignedHeaders=host;x-amz-content-sha256;x-amz-date;x-amz-security-token, Signature=',
            $request->getHeaderLine('Authorization'),
        );
    }

    public function testAwsSigV4SignerProducesExpectedSignatureWithoutSessionToken(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $signer = new AwsSigV4Signer(
            accessKeyId: 'AKIDEXAMPLE',
            secretAccessKey: 'wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY',
            region: 'sa-east-1',
            service: 'ses',
            clock: $clock,
        );

        $payload = '{"hello":"world"}';
        $headers = $signer->sign('POST', 'https://email.sa-east-1.amazonaws.com/v2/email/outbound-emails?b=2&a=1', $payload);

        self::assertArrayNotHasKey('X-Amz-Security-Token', $headers);
        self::assertSame('20231114T221320Z', $headers['X-Amz-Date']);
        self::assertSame(hash('sha256', $payload), $headers['X-Amz-Content-Sha256']);

        $canonicalRequest = implode("\n", [
            'POST',
            '/v2/email/outbound-emails',
            'a=1&b=2',
            "host:email.sa-east-1.amazonaws.com\n"
                . 'x-amz-content-sha256:' . hash('sha256', $payload) . "\n"
                . "x-amz-date:20231114T221320Z\n",
            'host;x-amz-content-sha256;x-amz-date',
            hash('sha256', $payload),
        ]);
        $scope = '20231114/sa-east-1/ses/aws4_request';
        $stringToSign = "AWS4-HMAC-SHA256\n20231114T221320Z\n{$scope}\n" . hash('sha256', $canonicalRequest);
        $kDate = hash_hmac('sha256', '20231114', 'AWS4wJalrXUtnFEMI/K7MDENG+bPxRfiCYEXAMPLEKEY', true);
        $kRegion = hash_hmac('sha256', 'sa-east-1', $kDate, true);
        $kService = hash_hmac('sha256', 'ses', $kRegion, true);
        $kSigning = hash_hmac('sha256', 'aws4_request', $kService, true);
        $expectedSignature = hash_hmac('sha256', $stringToSign, $kSigning);

        self::assertSame(
            "AWS4-HMAC-SHA256 Credential=AKIDEXAMPLE/{$scope}, SignedHeaders=host;x-amz-content-sha256;x-amz-date, Signature={$expectedSignature}",
            $headers['Authorization'],
        );
    }

    #[DataProvider('recipientNormalizationProvider')]
    public function testRecipientNormalizationAcceptsStringsAndPairs(mixed $input, string $expectedFormatted): void
    {
        $client = new SpyHttpClient([new Response(200, [], '{"id":"ok"}')]);
        $mailer = new ResendMailer('re_key', 'from@example.com', '', $client);

        $mailer->addEmail($input)->send('Test', 'Body');

        $payload = json_decode((string) $client->requests[0]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame([$expectedFormatted], $payload['to']);
    }

    /**
     * @return iterable<string,array{0:mixed,1:string}>
     */
    public static function recipientNormalizationProvider(): iterable
    {
        yield 'plain string' => ['user@example.com', 'user@example.com'];
        yield 'trimmed string' => ['  user@example.com  ', 'user@example.com'];
        yield 'tuple pair' => [['user@example.com', 'Diogo'], 'Diogo <user@example.com>'];
        yield 'tuple without name' => [['user@example.com'], 'user@example.com'];
        yield 'assoc array' => [['email' => 'user@example.com', 'name' => 'Maria'], 'Maria <user@example.com>'];
        yield 'value object' => [new MailRecipient('user@example.com', 'Neo'), 'Neo <user@example.com>'];
    }

    public function testInvalidOrEmptyRecipientsAreRejectedCleanly(): void
    {
        $mailer = new ResendMailer('re_key', 'from@example.com');

        try {
            $mailer->addEmail('');
            self::fail('Expected InvalidArgumentException for empty string recipient.');
        } catch (InvalidArgumentException) {
        }

        try {
            $mailer->addEmail(['', 'Alice']);
            self::fail('Expected InvalidArgumentException for empty tuple recipient.');
        } catch (InvalidArgumentException) {
        }

        try {
            $mailer->addEmail("bad@example.com\r\nBcc: evil@example.com");
            self::fail('Expected InvalidArgumentException for header injection.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(TransportException::class);
        $mailer->send('No recipients', 'Body');
    }

    public function testSendWithoutFromEmailThrowsTransportException(): void
    {
        $client = new SpyHttpClient();
        $mailer = new ResendMailer('re_key', '', '', $client);

        $this->expectException(TransportException::class);
        $mailer->addEmail('user@example.com')->send('Subject', 'Body');
    }

    public function testHttpErrorStatusThrowsTransportExceptionWithDetails(): void
    {
        $client = new SpyHttpClient([
            new Response(422, [], '{"message":"Invalid domain"}'),
        ]);
        $mailer = new ResendMailer('re_key', 'from@example.com', '', $client);

        try {
            $mailer->addEmail('user@example.com')->send('Subject', 'Body');
            self::fail('Expected TransportException on HTTP 422.');
        } catch (TransportException $e) {
            self::assertSame(422, $e->statusCode);
            self::assertSame('Resend', $e->provider);
            self::assertSame('{"message":"Invalid domain"}', $e->responseBody);
            self::assertStringContainsString('422', $e->getMessage());
        }
    }

    public function testClientExceptionIsWrappedInTransportException(): void
    {
        $previous = new FakePsr18Exception('Connection timed out');
        $client = new SpyHttpClient([$previous]);
        $mailer = new PostmarkMailer('pm_token', 'from@example.com', '', $client);

        try {
            $mailer->addEmail('user@example.com')->send('Subject', 'Body');
            self::fail('Expected TransportException when HTTP client fails.');
        } catch (TransportException $e) {
            self::assertSame('Postmark', $e->provider);
            self::assertSame($previous, $e->getPrevious());
        }
    }

    public function testStateIsStrictlyResetAfterSuccessAndFailureInPersistentRuntime(): void
    {
        $client = new SpyHttpClient([
            new Response(200, [], '{"id":"1"}'),
            new Response(200, [], '{"id":"2"}'),
            new Response(500, [], 'Server error'),
            new Response(200, [], '{"id":"4"}'),
        ]);

        $mailer = new ResendMailer('re_key', 'default@example.com', 'Default App', $client);

        // 1) Envio com override de remetente, CC e BCC
        $mailer
            ->setFrom('custom@example.com', 'Custom')
            ->addEmail('first@example.com')
            ->addEmailCc('cc@example.com')
            ->addEmailBcc('bcc@example.com')
            ->send('First', 'Body 1');

        // 2) Segundo envio NÃO pode herdar remetente nem destinatários do primeiro
        $mailer
            ->addEmail('second@example.com')
            ->send('Second', 'Body 2');

        $secondPayload = json_decode((string) $client->requests[1]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Default App <default@example.com>', $secondPayload['from']);
        self::assertSame(['second@example.com'], $secondPayload['to']);
        self::assertArrayNotHasKey('cc', $secondPayload);
        self::assertArrayNotHasKey('bcc', $secondPayload);

        // 3) Terceiro envio falha com HTTP 500
        try {
            $mailer
                ->setFrom('leaked@example.com', 'Leaked')
                ->addEmail('leaked-to@example.com')
                ->addEmailCc('leaked-cc@example.com')
                ->addEmailBcc('leaked-bcc@example.com')
                ->send('Third', 'Body 3');
            self::fail('Expected TransportException.');
        } catch (TransportException) {
        }

        // 4) Quarto envio após falha NÃO pode vazar estado do terceiro
        $mailer
            ->addEmail('clean@example.com')
            ->send('Fourth', 'Body 4');

        $fourthPayload = json_decode((string) $client->requests[3]->getBody(), true, 512, JSON_THROW_ON_ERROR);
        self::assertSame('Default App <default@example.com>', $fourthPayload['from']);
        self::assertSame(['clean@example.com'], $fourthPayload['to']);
        self::assertArrayNotHasKey('cc', $fourthPayload);
        self::assertArrayNotHasKey('bcc', $fourthPayload);

        // 5) reset() explícito descarta estado antes de send()
        $mailer
            ->setFrom('aborted@example.com', 'Aborted')
            ->addEmail('aborted@example.com')
            ->reset();

        $this->expectException(TransportException::class);
        $mailer->send('Should fail without recipients', 'Body');
    }

    public function testInvalidMailerConfigurationsThrowInvalidArgumentException(): void
    {
        $cases = [
            static fn (): ResendMailer => new ResendMailer(''),
            static fn (): PostmarkMailer => new PostmarkMailer(''),
            static fn (): MailgunMailer => new MailgunMailer('', 'mg.example.com'),
            static fn (): MailgunMailer => new MailgunMailer('key', ''),
            static fn (): MailgunMailer => new MailgunMailer('key', 'mg.example.com', 'ap-south'),
            static fn (): BrevoMailer => new BrevoMailer(''),
            static fn (): SesMailer => new SesMailer('', 'secret', 'us-east-1'),
            static fn (): SesMailer => new SesMailer('key', '', 'us-east-1'),
            static fn (): SesMailer => new SesMailer('key', 'secret', ''),
        ];

        foreach ($cases as $factory) {
            try {
                $factory();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
