<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * Transport HTTP de e-mail para a API v3 do Mailgun (regiões US e EU).
 */
final class MailgunMailer extends AbstractHttpMailer
{
    private readonly string $apiKey;
    private readonly string $endpoint;

    public function __construct(
        #[SensitiveParameter] string $apiKey,
        string $domain,
        string $region = 'us',
        string $fromEmail = '',
        string $fromName = '',
        ?ClientInterface $httpClient = null,
    ) {
        parent::__construct($fromEmail, $fromName, $httpClient);

        $apiKey = trim($apiKey);
        $domain = trim($domain);
        $normalizedRegion = strtolower(trim($region));

        if ($apiKey === '') {
            throw new InvalidArgumentException('Mailgun API key must not be empty.');
        }

        if ($domain === '') {
            throw new InvalidArgumentException('Mailgun domain must not be empty.');
        }

        $baseUrl = match ($normalizedRegion) {
            'us' => 'https://api.mailgun.net/v3',
            'eu' => 'https://api.eu.mailgun.net/v3',
            default => throw new InvalidArgumentException('Mailgun region must be "us" or "eu".'),
        };

        $this->apiKey = $apiKey;
        $this->endpoint = sprintf('%s/%s/messages', $baseUrl, rawurlencode($domain));
    }

    protected function dispatchPayload(MailPayload $payload): bool
    {
        $fields = [
            'from' => $payload->formattedFrom(),
            'to' => implode(', ', self::formatRecipients($payload->to)),
            'subject' => $payload->subject,
            $payload->isHtml ? 'html' : 'text' => $payload->body,
        ];

        if ($payload->cc !== []) {
            $fields['cc'] = implode(', ', self::formatRecipients($payload->cc));
        }

        if ($payload->bcc !== []) {
            $fields['bcc'] = implode(', ', self::formatRecipients($payload->bcc));
        }

        $this->postForm('Mailgun', $this->endpoint, $fields, [
            'Authorization' => 'Basic ' . base64_encode('api:' . $this->apiKey),
        ]);

        return true;
    }
}
