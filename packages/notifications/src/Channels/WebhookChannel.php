<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use GuzzleHttp\Client as GuzzleClient;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationChannelInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\WebhookMessage;
use Psr\Http\Client\ClientInterface;

/** Canal de notificações via HTTP POST JSON utilizando cliente PSR-18. */
final class WebhookChannel implements NotificationChannelInterface
{
    private readonly ClientInterface $httpClient;

    public function __construct(?ClientInterface $httpClient = null)
    {
        $this->httpClient = $httpClient ?? new GuzzleClient();
    }

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $callback = [$notification, 'toWebhook'];
        if (!is_callable($callback)) {
            throw new NotificationException(sprintf(
                'Notification "%s" must implement a public toWebhook() method for the webhook channel.',
                $notification::class,
            ));
        }

        $message = $callback($notifiable);
        if (!$message instanceof WebhookMessage) {
            throw new NotificationException(sprintf(
                'Notification "%s"::toWebhook() must return an instance of %s.',
                $notification::class,
                WebhookMessage::class,
            ));
        }

        $url = $message->url;
        if ($url === '') {
            $route = $notifiable->routeNotificationFor('webhook');
            $url = is_string($route) ? $route : '';
        }

        if ($url === '') {
            throw new NotificationException(sprintf(
                'No webhook URL resolved for notifiable "%s".',
                $notifiable->notifiableId(),
            ));
        }

        HttpPostClient::postJson($this->httpClient, $url, $message->payload, $message->headers, 'webhook');
    }
}
