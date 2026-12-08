<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationChannelInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\WebPushMessage;
use Throwable;

/** Canal de notificações via Web Push utilizando WebPushTransportInterface. */
final class WebPushChannel implements NotificationChannelInterface
{
    public function __construct(
        private readonly WebPushTransportInterface $transport,
    ) {
    }

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $callback = [$notification, 'toWebPush'];
        if (!is_callable($callback)) {
            throw new NotificationException(sprintf(
                'Notification "%s" must implement a public toWebPush() method for the webpush channel.',
                $notification::class,
            ));
        }

        $message = $callback($notifiable);
        if (!$message instanceof WebPushMessage) {
            throw new NotificationException(sprintf(
                'Notification "%s"::toWebPush() must return an instance of %s.',
                $notification::class,
                WebPushMessage::class,
            ));
        }

        $subscriptions = self::resolveSubscriptions($notifiable->routeNotificationFor('webpush'));
        if ($subscriptions === []) {
            throw new NotificationException(sprintf(
                'No WebPush subscription resolved for notifiable "%s".',
                $notifiable->notifiableId(),
            ));
        }

        try {
            foreach ($subscriptions as $subscription) {
                $this->transport->send($subscription, $message);
            }
        } catch (NotificationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new NotificationException('Failed to send WebPush notification: ' . $e->getMessage(), 0, $e);
        }
    }

    /**
     * @return list<string|array<string,mixed>>
     */
    private static function resolveSubscriptions(mixed $route): array
    {
        if (is_string($route)) {
            return $route !== '' ? [$route] : [];
        }

        if (!is_array($route) || $route === []) {
            return [];
        }

        if (isset($route['endpoint']) && is_string($route['endpoint']) && $route['endpoint'] !== '') {
            return [$route];
        }

        if (!array_is_list($route)) {
            return [];
        }

        $subscriptions = [];
        foreach ($route as $item) {
            if (is_string($item) && $item !== '') {
                $subscriptions[] = $item;

                continue;
            }

            if (is_array($item) && isset($item['endpoint']) && is_string($item['endpoint']) && $item['endpoint'] !== '') {
                $subscriptions[] = $item;
            }
        }

        return $subscriptions;
    }
}
