<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use InvalidArgumentException;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/**
 * Transport HTTP de e-mail para a API REST do Postmark (`POST https://api.postmarkapp.com/email`).
 */
final class PostmarkMailer extends AbstractHttpMailer
{
    private readonly string $serverToken;
    private readonly ?string $messageStream;
    private readonly string $endpoint;

    public function __construct(
        #[SensitiveParameter] string $serverToken,
        string $fromEmail = '',
        string $fromName = '',
        ?ClientInterface $httpClient = null,
        ?string $messageStream = null,
        string $endpoint = 'https://api.postmarkapp.com/email',
    ) {
        parent::__construct($fromEmail, $fromName, $httpClient);

        $serverToken = trim($serverToken);
        $endpoint = trim($endpoint);
        $messageStream = $messageStream !== null ? trim($messageStream) : null;

        if ($serverToken === '') {
            throw new InvalidArgumentException('Postmark server token must not be empty.');
        }

        if ($endpoint === '') {
            throw new InvalidArgumentException('Postmark endpoint must not be empty.');
        }

        $this->serverToken = $serverToken;
        $this->messageStream = $messageStream !== null && $messageStream !== '' ? $messageStream : null;
        $this->endpoint = $endpoint;
    }

    protected function dispatchPayload(MailPayload $payload): bool
    {
        $body = [
            'From' => $payload->formattedFrom(),
            'To' => implode(', ', self::formatRecipients($payload->to)),
            'Subject' => $payload->subject,
            $payload->isHtml ? 'HtmlBody' : 'TextBody' => $payload->body,
        ];

        if ($payload->cc !== []) {
            $body['Cc'] = implode(', ', self::formatRecipients($payload->cc));
        }

        if ($payload->bcc !== []) {
            $body['Bcc'] = implode(', ', self::formatRecipients($payload->bcc));
        }

        if ($this->messageStream !== null) {
            $body['MessageStream'] = $this->messageStream;
        }

        $this->postJson('Postmark', $this->endpoint, $body, [
            'X-Postmark-Server-Token' => $this->serverToken,
        ]);

        return true;
    }
}
