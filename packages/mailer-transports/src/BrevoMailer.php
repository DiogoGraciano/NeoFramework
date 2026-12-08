<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * Transport HTTP de e-mail para a API v3 do Brevo (`POST https://api.brevo.com/v3/smtp/email`).
 */
final class BrevoMailer extends AbstractHttpMailer
{
    private readonly string $apiKey;
    private readonly string $endpoint;

    public function __construct(
        #[SensitiveParameter] string $apiKey,
        string $fromEmail = '',
        string $fromName = '',
        ?ClientInterface $httpClient = null,
        string $endpoint = 'https://api.brevo.com/v3/smtp/email',
    ) {
        parent::__construct($fromEmail, $fromName, $httpClient);

        $apiKey = trim($apiKey);
        $endpoint = trim($endpoint);

        if ($apiKey === '') {
            throw new InvalidArgumentException('Brevo API key must not be empty.');
        }

        if ($endpoint === '') {
            throw new InvalidArgumentException('Brevo endpoint must not be empty.');
        }

        $this->apiKey = $apiKey;
        $this->endpoint = $endpoint;
    }

    protected function dispatchPayload(MailPayload $payload): bool
    {
        $body = [
            'sender' => self::formatBrevoParty(new MailRecipient($payload->fromEmail, $payload->fromName)),
            'to' => self::formatBrevoParties($payload->to),
            'subject' => $payload->subject,
            $payload->isHtml ? 'htmlContent' : 'textContent' => $payload->body,
        ];

        if ($payload->cc !== []) {
            $body['cc'] = self::formatBrevoParties($payload->cc);
        }

        if ($payload->bcc !== []) {
            $body['bcc'] = self::formatBrevoParties($payload->bcc);
        }

        $this->postJson('Brevo', $this->endpoint, $body, [
            'api-key' => $this->apiKey,
        ]);

        return true;
    }

    /**
     * @param list<MailRecipient> $recipients
     * @return list<array{email:string,name?:string}>
     */
    private static function formatBrevoParties(array $recipients): array
    {
        return array_map(
            static fn (MailRecipient $recipient): array => self::formatBrevoParty($recipient),
            $recipients,
        );
    }

    /**
     * @return array{email:string,name?:string}
     */
    private static function formatBrevoParty(MailRecipient $recipient): array
    {
        $party = ['email' => $recipient->email];
        if ($recipient->name !== '') {
            $party['name'] = $recipient->name;
        }

        return $party;
    }
}
