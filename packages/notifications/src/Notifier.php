<?php
declare(strict_types=1);

namespace NeoFramework\Notifications;

use DateTimeImmutable;
use InvalidArgumentException;
use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\Interfaces\Client;
use NeoFramework\Core\Jobs\QueueManager;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationChannelInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Contracts\ShouldQueueInterface;
use NeoFramework\Notifications\Events\NotificationFailed;
use NeoFramework\Notifications\Events\NotificationSending;
use NeoFramework\Notifications\Events\NotificationSent;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Jobs\SendNotificationJob;
use Psr\EventDispatcher\EventDispatcherInterface;
use Throwable;

/** Roteador central de notificações multicanal com suporte a fila e eventos PSR-14. */
final class Notifier implements NotifierInterface
{
    /** @var array<string,NotificationChannelInterface> */
    private array $channels = [];

    /**
     * @param array<string,NotificationChannelInterface> $channels
     */
    public function __construct(
        array $channels = [],
        private readonly ?EventDispatcherInterface $dispatcher = null,
        private readonly ?Client $queue = null,
    ) {
        foreach ($channels as $name => $channel) {
            $this->registerChannel($name, $channel);
        }
    }

    public function registerChannel(string $name, NotificationChannelInterface $channel): self
    {
        if ($name === '') {
            throw new InvalidArgumentException('Notification channel name cannot be empty.');
        }

        $this->channels[$name] = $channel;

        return $this;
    }

    public function hasChannel(string $name): bool
    {
        return isset($this->channels[$name]);
    }

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        if (!$notification instanceof ShouldQueueInterface) {
            $this->sendNow($notifiable, $notification);

            return;
        }

        $channels = $notification->via($notifiable);
        if ($channels === []) {
            return;
        }

        $queueClient = $this->resolveQueueClient();
        $queueName = $notification->queueName() !== '' ? $notification->queueName() : 'default';
        $delay = $notification->delaySeconds();
        $payload = $notification->toQueuePayload();

        foreach ($channels as $channelName) {
            $route = $notifiable->routeNotificationFor($channelName);
            $args = [
                'notificationClass' => $notification::class,
                'notificationPayload' => $payload,
                'notifiableId' => $notifiable->notifiableId(),
                'notifiableRoutes' => $route !== null ? [$channelName => $route] : [],
                'channel' => $channelName,
            ];

            if ($delay !== null && $delay > 0) {
                $schedule = new DateTimeImmutable(sprintf('+%d seconds', $delay));
                $job = new JobEntity(SendNotificationJob::class, $args, $schedule);
                $queued = $queueClient->scheduleJob($job, $queueName);
            } else {
                $job = new JobEntity(SendNotificationJob::class, $args);
                $queued = $queueClient->enqueue($job, $queueName);
            }

            if (!$queued) {
                throw new NotificationException(sprintf(
                    'Failed to enqueue notification "%s" on channel "%s" (queue "%s").',
                    $notification::class,
                    $channelName,
                    $queueName,
                ));
            }
        }
    }

    /**
     * @param list<string>|null $channels
     */
    public function sendNow(NotifiableInterface $notifiable, NotificationInterface $notification, ?array $channels = null): void
    {
        $targetChannels = $channels ?? $notification->via($notifiable);

        foreach ($targetChannels as $channelName) {
            $this->dispatch(new NotificationSending($notifiable, $notification, $channelName));
            $startedAt = microtime(true);

            try {
                $channel = $this->channels[$channelName] ?? throw new NotificationException(sprintf(
                    'Notification channel "%s" is not registered.',
                    $channelName,
                ));

                $channel->send($notifiable, $notification);
                $durationMs = (microtime(true) - $startedAt) * 1000;
                $this->dispatch(new NotificationSent($notifiable, $notification, $channelName, $durationMs));
            } catch (Throwable $exception) {
                $durationMs = (microtime(true) - $startedAt) * 1000;
                $this->dispatch(new NotificationFailed($notifiable, $notification, $channelName, $exception, $durationMs));

                throw $exception;
            }
        }
    }

    private function resolveQueueClient(): Client
    {
        if ($this->queue !== null) {
            return $this->queue;
        }

        try {
            return QueueManager::getInstance()->getClient();
        } catch (Throwable $e) {
            throw new NotificationException('Failed to resolve queue client for notification: ' . $e->getMessage(), 0, $e);
        }
    }

    private function dispatch(object $event): void
    {
        $this->dispatcher?->dispatch($event);
    }
}
