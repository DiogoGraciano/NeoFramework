<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Testing;

use InvalidArgumentException;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Contracts\ShouldQueueInterface;
use NeoFramework\Notifications\NotifierInterface;
use PHPUnit\Framework\Assert;

/**
 * Notifier em memória para testes sem executar canais reais ou filas externas.
 */
final class FakeNotifier implements NotifierInterface
{
    /** @var list<array{notifiable:NotifiableInterface,notification:NotificationInterface,channels:list<string>,queued:bool}> */
    private array $sent = [];

    public function send(NotifiableInterface $notifiable, NotificationInterface $notification): void
    {
        $this->sent[] = [
            'notifiable' => $notifiable,
            'notification' => $notification,
            'channels' => $notification->via($notifiable),
            'queued' => $notification instanceof ShouldQueueInterface,
        ];
    }

    /**
     * @param list<string>|null $channels
     */
    public function sendNow(NotifiableInterface $notifiable, NotificationInterface $notification, ?array $channels = null): void
    {
        $this->sent[] = [
            'notifiable' => $notifiable,
            'notification' => $notification,
            'channels' => $channels ?? $notification->via($notifiable),
            'queued' => false,
        ];
    }

    /**
     * @param callable(NotificationInterface,list<string>,NotifiableInterface):bool|null $filter
     */
    public function assertSentTo(
        NotifiableInterface|string $notifiable,
        ?string $notificationClass = null,
        ?callable $filter = null,
    ): void {
        $expectedId = $notifiable instanceof NotifiableInterface ? $notifiable->notifiableId() : $notifiable;
        $matches = $this->matchingEntries($expectedId, $notificationClass, $filter);

        Assert::assertGreaterThan(
            0,
            count($matches),
            sprintf(
                'Nenhuma notificação%s foi enviada para "%s".',
                $notificationClass !== null ? " {$notificationClass}" : '',
                $expectedId,
            ),
        );
    }

    /**
     * @param callable(NotificationInterface,list<string>,NotifiableInterface):bool|null $filter
     */
    public function assertNotSentTo(
        NotifiableInterface|string $notifiable,
        ?string $notificationClass = null,
        ?callable $filter = null,
    ): void {
        $expectedId = $notifiable instanceof NotifiableInterface ? $notifiable->notifiableId() : $notifiable;
        $matches = $this->matchingEntries($expectedId, $notificationClass, $filter);

        Assert::assertCount(
            0,
            $matches,
            sprintf(
                'Notificação%s foi enviada para "%s" e não deveria.',
                $notificationClass !== null ? " {$notificationClass}" : '',
                $expectedId,
            ),
        );
    }

    public function assertSentTimes(string|int $notificationClassOrTimes, ?int $times = null): void
    {
        if (is_int($notificationClassOrTimes)) {
            Assert::assertCount(
                $notificationClassOrTimes,
                $this->sent,
                sprintf('Esperado %d notificação(ões), encontrado %d.', $notificationClassOrTimes, count($this->sent)),
            );

            return;
        }

        if ($times === null) {
            throw new InvalidArgumentException('Expected count must be provided when filtering by notification class.');
        }

        $actual = count(array_filter(
            $this->sent,
            static fn (array $entry): bool => $entry['notification'] instanceof $notificationClassOrTimes,
        ));

        Assert::assertSame(
            $times,
            $actual,
            sprintf('Esperado %d notificação(ões) %s, encontrado %d.', $times, $notificationClassOrTimes, $actual),
        );
    }

    public function assertNothingSent(): void
    {
        Assert::assertSame([], $this->sent, 'Nenhuma notificação deveria ter sido enviada.');
    }

    /**
     * @return list<array{notifiable:NotifiableInterface,notification:NotificationInterface,channels:list<string>,queued:bool}>
     */
    public function sent(): array
    {
        return $this->sent;
    }

    public function reset(): void
    {
        $this->sent = [];
    }

    /**
     * @param callable(NotificationInterface,list<string>,NotifiableInterface):bool|null $filter
     * @return list<array{notifiable:NotifiableInterface,notification:NotificationInterface,channels:list<string>,queued:bool}>
     */
    private function matchingEntries(
        string $notifiableId,
        ?string $notificationClass,
        ?callable $filter,
    ): array {
        $matches = [];

        foreach ($this->sent as $entry) {
            if ($entry['notifiable']->notifiableId() !== $notifiableId) {
                continue;
            }
            if ($notificationClass !== null && !$entry['notification'] instanceof $notificationClass) {
                continue;
            }
            if ($filter !== null && !$filter($entry['notification'], $entry['channels'], $entry['notifiable'])) {
                continue;
            }

            $matches[] = $entry;
        }

        return $matches;
    }
}
