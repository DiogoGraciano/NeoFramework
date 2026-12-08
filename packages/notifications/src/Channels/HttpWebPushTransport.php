<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use GuzzleHttp\Client as GuzzleClient;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\WebPushMessage;
use Psr\Http\Client\ClientInterface;

/** Transporte HTTP PSR-18 para envio direto ao endpoint ou via gateway Web Push. */
final class HttpWebPushTransport implements WebPushTransportInterface
{
    private readonly ClientInterface $httpClient;

    /**
     * @param array<string,string> $defaultHeaders
     */
    public function __construct(
        ?ClientInterface $httpClient = null,
        private readonly ?string $gatewayUrl = null,
        private readonly array $defaultHeaders = [],
    ) {
        $this->httpClient = $httpClient ?? new GuzzleClient();
    }

    /**
     * @param string|array<string,mixed> $subscription
     */
    public function send(string|array $subscription, WebPushMessage $message): void
    {
        $headers = $this->defaultHeaders;

        if (is_array($subscription) && isset($subscription['headers']) && is_array($subscription['headers'])) {
            foreach ($subscription['headers'] as $name => $value) {
                if (is_string($name) && is_string($value)) {
                    $headers[$name] = $value;
                }
            }
        }

        if ($message->ttl >= 0) {
            $headers = HttpPostClient::ensureHeader($headers, 'TTL', (string) $message->ttl);
        }

        if ($this->gatewayUrl !== null && $this->gatewayUrl !== '') {
            $payload = [
                'subscription' => is_string($subscription) ? ['endpoint' => $subscription] : $subscription,
                'notification' => $message->toArray(),
                'ttl' => $message->ttl,
            ];

            HttpPostClient::postJson($this->httpClient, $this->gatewayUrl, $payload, $headers, 'WebPush');

            return;
        }

        $endpoint = is_string($subscription)
            ? $subscription
            : (isset($subscription['endpoint']) && is_string($subscription['endpoint']) ? $subscription['endpoint'] : '');

        if ($endpoint === '') {
            throw new NotificationException('WebPush subscription must provide a non-empty endpoint URL.');
        }

        HttpPostClient::postJson($this->httpClient, $endpoint, $message->toArray(), $headers, 'WebPush');
    }
}
