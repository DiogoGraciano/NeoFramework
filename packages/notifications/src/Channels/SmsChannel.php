<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationChannelInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\SmsMessage;
use Throwable;

/** Canal de notificações via SMS com transporte desacoplado por SmsTransportInterface. */
final class SmsChannel implements NotificationChannelInterface
{
    public function __construct(
        private readonly SmsTransportInterface $transport,
    ) {
    }

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $callback = [$notification, 'toSms'];
        if (!is_callable($callback)) {
            throw new NotificationException(sprintf(
                'Notification "%s" must implement a public toSms() method for the sms channel.',
                $notification::class,
            ));
        }

        $message = $callback($notifiable);
        if (!$message instanceof SmsMessage) {
            throw new NotificationException(sprintf(
                'Notification "%s"::toSms() must return an instance of %s.',
                $notification::class,
                SmsMessage::class,
            ));
        }

        $to = $message->to;
        if ($to === '') {
            $route = $notifiable->routeNotificationFor('sms');
            $to = is_string($route) ? $route : '';
        }

        if ($to === '') {
            throw new NotificationException(sprintf(
                'No SMS recipient resolved for notifiable "%s".',
                $notifiable->notifiableId(),
            ));
        }

        $resolved = $to === $message->to
            ? $message
            : new SmsMessage($to, $message->content, $message->from);

        try {
            $this->transport->send($resolved);
        } catch (NotificationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new NotificationException('Failed to send SMS notification: ' . $e->getMessage(), 0, $e);
        }
    }
}
