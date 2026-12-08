<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * Transport HTTP de e-mail para o AWS SES v2 com assinatura SigV4 nativa.
 */
final class SesMailer extends AbstractHttpMailer
{
    private readonly string $endpoint;
    private readonly AwsSigV4Signer $signer;

    public function __construct(
        #[SensitiveParameter] string $accessKeyId,
        #[SensitiveParameter] string $secretAccessKey,
        string $region = 'us-east-1',
        string $fromEmail = '',
        string $fromName = '',
        ?ClientInterface $httpClient = null,
        ?ClockInterface $clock = null,
        #[SensitiveParameter] ?string $sessionToken = null,
    ) {
        parent::__construct($fromEmail, $fromName, $httpClient);

        $region = trim($region);
        if ($region === '') {
            throw new InvalidArgumentException('AWS SES region must not be empty.');
        }

        $this->endpoint = sprintf('https://email.%s.amazonaws.com/v2/email/outbound-emails', $region);
        $this->signer = new AwsSigV4Signer(
            accessKeyId: $accessKeyId,
            secretAccessKey: $secretAccessKey,
            region: $region,
            service: 'ses',
            sessionToken: $sessionToken,
            clock: $clock ?? new SystemClock(),
        );
    }

    protected function dispatchPayload(MailPayload $payload): bool
    {
        $destination = [
            'ToAddresses' => self::formatRecipients($payload->to),
        ];

        if ($payload->cc !== []) {
            $destination['CcAddresses'] = self::formatRecipients($payload->cc);
        }

        if ($payload->bcc !== []) {
            $destination['BccAddresses'] = self::formatRecipients($payload->bcc);
        }

        $body = [
            'FromEmailAddress' => $payload->formattedFrom(),
            'Destination' => $destination,
            'Content' => [
                'Simple' => [
                    'Subject' => [
                        'Data' => $payload->subject,
                        'Charset' => 'UTF-8',
                    ],
                    'Body' => [
                        $payload->isHtml ? 'Html' : 'Text' => [
                            'Data' => $payload->body,
                            'Charset' => 'UTF-8',
                        ],
                    ],
                ],
            ],
        ];

        $json = $this->encodeJson('AWS SES', $body);
        $headers = $this->signer->sign('POST', $this->endpoint, $json);

        $this->postRaw('AWS SES', $this->endpoint, $json, 'application/json', $headers);

        return true;
    }
}
