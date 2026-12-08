<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * Transport HTTP de e-mail para a API v1 do Resend (`POST https://api.resend.com/emails`).
 */
final class ResendMailer extends AbstractHttpMailer
{
    private readonly string $apiKey;
    private readonly string $endpoint;

    public function __construct(
        #[SensitiveParameter] string $apiKey,
        string $fromEmail = '',
        string $fromName = '',
        ?ClientInterface $httpClient = null,
        string $endpoint = 'https://api.resend.com/emails',
    ) {
        parent::__construct($fromEmail, $fromName, $httpClient);

        $apiKey = trim($apiKey);
        $endpoint = trim($endpoint);

        if ($apiKey === '') {
            throw new InvalidArgumentException('Resend API key must not be empty.');
        }

        if ($endpoint === '') {
            throw new InvalidArgumentException('Resend endpoint must not be empty.');
        }

        $this->apiKey = $apiKey;
        $this->endpoint = $endpoint;
    }

    protected function dispatchPayload(MailPayload $payload): bool
    {
        $body = [
            'from' => $payload->formattedFrom(),
            'to' => self::formatRecipients($payload->to),
            'subject' => $payload->subject,
            $payload->isHtml ? 'html' : 'text' => $payload->body,
        ];

        if ($payload->cc !== []) {
            $body['cc'] = self::formatRecipients($payload->cc);
        }

        if ($payload->bcc !== []) {
            $body['bcc'] = self::formatRecipients($payload->bcc);
        }

        $this->postJson('Resend', $this->endpoint, $body, [
            'Authorization' => 'Bearer ' . $this->apiKey,
        ]);

        return true;
    }
}
