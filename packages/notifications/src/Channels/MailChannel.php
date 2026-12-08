<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use NeoFramework\Core\Mail\MailerInterface;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationChannelInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Messages\MailMessage;
use Throwable;

/** Canal de notificações via e-mail utilizando NeoFramework Core MailerInterface. */
final class MailChannel implements NotificationChannelInterface
{
    public function __construct(
        private readonly MailerInterface $mailer,
    ) {
    }

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $callback = [$notification, 'toMail'];
        if (!is_callable($callback)) {
            throw new NotificationException(sprintf(
                'Notification "%s" must implement a public toMail() method for the mail channel.',
                $notification::class,
            ));
        }

        $message = $callback($notifiable);
        if (!$message instanceof MailMessage) {
            throw new NotificationException(sprintf(
                'Notification "%s"::toMail() must return an instance of %s.',
                $notification::class,
                MailMessage::class,
            ));
        }

        $recipients = self::resolveRecipients($notifiable->routeNotificationFor('mail'));
        if ($recipients === []) {
            throw new NotificationException(sprintf(
                'No mail recipient resolved for notifiable "%s".',
                $notifiable->notifiableId(),
            ));
        }

        try {
            $this->mailer->addEmail(...$recipients);

            if ($message->cc !== []) {
                $this->mailer->addEmailCc(...$message->cc);
            }
            if ($message->bcc !== []) {
                $this->mailer->addEmailBcc(...$message->bcc);
            }
            if ($message->fromEmail !== null && $message->fromEmail !== '') {
                $this->mailer->setFrom($message->fromEmail, $message->fromName);
            }

            $sent = $this->mailer->send($message->subject, $message->body, $message->isHtml);
        } catch (NotificationException $e) {
            throw $e;
        } catch (Throwable $e) {
            throw new NotificationException('Failed to send mail notification: ' . $e->getMessage(), 0, $e);
        }

        if (!$sent) {
            throw new NotificationException('Mailer rejected or failed to send mail notification.');
        }
    }

    /**
     * @return list<string|array{0:string,1:string}>
     */
    private static function resolveRecipients(mixed $route): array
    {
        if (is_string($route)) {
            return $route !== '' ? [$route] : [];
        }

        if (!is_array($route) || $route === []) {
            return [];
        }

        if (isset($route['email']) && is_string($route['email']) && $route['email'] !== '') {
            $name = isset($route['name']) && is_string($route['name']) ? $route['name'] : '';

            return [$name !== '' ? [$route['email'], $name] : $route['email']];
        }

        if (
            array_is_list($route)
            && count($route) === 2
            && is_string($route[0])
            && is_string($route[1])
            && filter_var($route[0], FILTER_VALIDATE_EMAIL) !== false
            && !str_contains($route[1], '@')
        ) {
            return [[$route[0], $route[1]]];
        }

        $recipients = [];
        foreach ($route as $key => $value) {
            if (is_string($key) && str_contains($key, '@')) {
                $recipients[] = is_string($value) && $value !== '' ? [$key, $value] : $key;

                continue;
            }

            if (is_string($value) && $value !== '') {
                $recipients[] = $value;

                continue;
            }

            if (is_array($value) && isset($value[0]) && is_string($value[0]) && $value[0] !== '') {
                $recipients[] = isset($value[1]) && is_string($value[1]) && $value[1] !== ''
                    ? [$value[0], $value[1]]
                    : $value[0];
            }
        }

        return $recipients;
    }
}
