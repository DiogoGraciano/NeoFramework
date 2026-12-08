<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Jobs;

use Closure;
use NeoFramework\Core\Abstract\Job;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\NotifierInterface;
use ReflectionClass;
use Throwable;

/**
 * Job de fila que reconstrói a notificação e o destinatário para entrega via Notifier::sendNow().
 */
final class SendNotificationJob extends Job
{
    private static ?Closure $notifierResolver = null;

    /**
     * @param array<string,mixed> $notificationPayload
     * @param array<string,mixed> $notifiableRoutes
     */
    public function __construct(
        private readonly string $notificationClass,
        private readonly array $notificationPayload,
        private readonly string $notifiableId,
        private readonly array $notifiableRoutes,
        private readonly string $channel,
    ) {
    }

    public static function setNotifierResolver(?callable $resolver): void
    {
        self::$notifierResolver = $resolver !== null ? $resolver(...) : null;
    }

    public function handle(): void
    {
        $notifier = $this->resolveNotifier();
        $notification = $this->reconstructNotification();
        $notifiable = $this->reconstructNotifiable();

        $notifier->sendNow($notifiable, $notification, [$this->channel]);
    }

    private function resolveNotifier(): NotifierInterface
    {
        if (self::$notifierResolver === null) {
            throw new NotificationException('No notifier resolver configured for SendNotificationJob.');
        }

        $notifier = (self::$notifierResolver)();
        if (!$notifier instanceof NotifierInterface) {
            throw new NotificationException('SendNotificationJob notifier resolver must return an instance of NotifierInterface.');
        }

        return $notifier;
    }

    private function reconstructNotification(): NotificationInterface
    {
        if (!class_exists($this->notificationClass) || !is_subclass_of($this->notificationClass, NotificationInterface::class)) {
            throw new NotificationException(sprintf(
                'Queued notification class "%s" does not implement %s.',
                $this->notificationClass,
                NotificationInterface::class,
            ));
        }

        $fromPayload = [$this->notificationClass, 'fromQueuePayload'];
        if (is_callable($fromPayload)) {
            $notification = $fromPayload($this->notificationPayload);
        } else {
            try {
                $notification = (new ReflectionClass($this->notificationClass))->newInstanceArgs($this->notificationPayload);
            } catch (Throwable $e) {
                throw new NotificationException(sprintf(
                    'Failed to reconstruct queued notification "%s": %s',
                    $this->notificationClass,
                    $e->getMessage(),
                ), 0, $e);
            }
        }

        if (!$notification instanceof NotificationInterface) {
            throw new NotificationException(sprintf(
                'Reconstructed notification "%s" is not an instance of %s.',
                $this->notificationClass,
                NotificationInterface::class,
            ));
        }

        return $notification;
    }

    private function reconstructNotifiable(): NotifiableInterface
    {
        return new class ($this->notifiableId, $this->notifiableRoutes) implements NotifiableInterface {
            /**
             * @param array<string,mixed> $routes
             */
            public function __construct(
                private readonly string $id,
                private readonly array $routes,
            ) {
            }

            public function notifiableId(): string
            {
                return $this->id;
            }

            public function routeNotificationFor(string $channel): mixed
            {
                return $this->routes[$channel] ?? null;
            }
        };
    }
}
