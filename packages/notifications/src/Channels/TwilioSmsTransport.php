<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use GuzzleHttp\Client as GuzzleClient;
use InvalidArgumentException;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\SmsMessage;
use Psr\Http\Client\ClientInterface;
use SensitiveParameter;

/** Transporte de SMS utilizando a API REST do Twilio via PSR-18. */
final class TwilioSmsTransport implements SmsTransportInterface
{
    private readonly ClientInterface $httpClient;
    private readonly string $baseUri;

    public function __construct(
        #[SensitiveParameter] private readonly string $accountSid,
        #[SensitiveParameter] private readonly string $authToken,
        private readonly string $from = '',
        ?ClientInterface $httpClient = null,
        string $baseUri = 'https://api.twilio.com/2010-04-01',
    ) {
        if ($accountSid === '' || $authToken === '') {
            throw new InvalidArgumentException('Twilio accountSid and authToken cannot be empty.');
        }

        $this->httpClient = $httpClient ?? new GuzzleClient();
        $this->baseUri = rtrim($baseUri, '/');
    }

    public function send(SmsMessage $message): void
    {
        $from = $message->from !== null && $message->from !== '' ? $message->from : $this->from;
        if ($from === '') {
            throw new NotificationException('Twilio SMS requires a non-empty sender ("from") address.');
        }

        $url = sprintf('%s/Accounts/%s/Messages.json', $this->baseUri, rawurlencode($this->accountSid));
        $headers = [
            'Authorization' => 'Basic ' . base64_encode($this->accountSid . ':' . $this->authToken),
            'Content-Type' => 'application/x-www-form-urlencoded',
        ];
        $body = http_build_query([
            'To' => $message->to,
            'From' => $from,
            'Body' => $message->content,
        ]);

        HttpPostClient::send($this->httpClient, 'POST', $url, $headers, $body, 'Twilio SMS');
    }
}
