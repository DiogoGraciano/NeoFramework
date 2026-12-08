<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use GuzzleHttp\Client as GuzzleClient;
use InvalidArgumentException;
use NeoFramework\Notifications\Messages\SmsMessage;
use Psr\Http\Client\ClientInterface;

/** Transporte de SMS baseado em webhook HTTP POST JSON via PSR-18. */
final class WebhookSmsTransport implements SmsTransportInterface
{
    private readonly ClientInterface $httpClient;

    /**
     * @param array<string,string> $headers
     */
    public function __construct(
        private readonly string $endpointUrl,
        private readonly ?string $defaultFrom = null,
        private readonly array $headers = [],
        ?ClientInterface $httpClient = null,
    ) {
        if ($endpointUrl === '') {
            throw new InvalidArgumentException('SMS webhook endpoint URL cannot be empty.');
        }

        $this->httpClient = $httpClient ?? new GuzzleClient();
    }

    public function send(SmsMessage $message): void
    {
        $payload = [
            'to' => $message->to,
            'content' => $message->content,
        ];

        $from = $message->from !== null && $message->from !== '' ? $message->from : $this->defaultFrom;
        if ($from !== null && $from !== '') {
            $payload['from'] = $from;
        }

        HttpPostClient::postJson($this->httpClient, $this->endpointUrl, $payload, $this->headers, 'SMS webhook');
    }
}
