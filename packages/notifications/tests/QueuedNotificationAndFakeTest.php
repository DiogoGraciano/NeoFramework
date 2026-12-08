<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Tests;

use NeoFramework\Core\Jobs\Entity\JobEntity;
use NeoFramework\Core\Jobs\JobProcessor;
use NeoFramework\Core\Testing\FakeDispatcher;
use NeoFramework\Core\Testing\FakeMailer;
use NeoFramework\Core\Testing\FakeQueue;
use NeoFramework\Notifications\Channels\MailChannel;
use NeoFramework\Notifications\Contracts\NotifiableInterface;
use NeoFramework\Notifications\Contracts\NotificationInterface;
use NeoFramework\Notifications\Contracts\ShouldQueueInterface;
use NeoFramework\Notifications\Events\NotificationSent;
use NeoFramework\Notifications\Exceptions\NotificationException;
use NeoFramework\Notifications\Jobs\SendNotificationJob;
use NeoFramework\Notifications\Messages\MailMessage;
use NeoFramework\Notifications\Notifier;
use NeoFramework\Notifications\Testing\FakeNotifier;
use PHPUnit\Framework\AssertionFailedError;
use PHPUnit\Framework\TestCase;

final class QueuedNotificationAndFakeTest extends TestCase
{
    protected function tearDown(): void
    {
        SendNotificationJob::setNotifierResolver(null);
        parent::tearDown();
    }

    public function testShouldQueueEnqueuesImmediateNotificationAndExecutesViaJobProcessor(): void
    {
        $mailer = new FakeMailer();
        $dispatcher = new FakeDispatcher();
        $queue = new FakeQueue();
        $notifier = new Notifier(
            channels: ['mail' => new MailChannel($mailer)],
            dispatcher: $dispatcher,
            queue: $queue,
        );

        SendNotificationJob::setNotifierResolver(static fn (): Notifier => $notifier);

        $notifiable = new QueueTestNotifiable('user-99', ['mail' => 'diogo@neo.test']);
        $notification = new ImmediateQueuedNotification('Pedido #55');

        $notifier->send($notifiable, $notification);

        $mailer->assertNothingSent();
        $queue->assertPushedTimes(SendNotificationJob::class, 1);
        $queue->assertPushed(
            SendNotificationJob::class,
            static fn (JobEntity $job, string $queueName): bool => $queueName === 'emails'
                && $job->getSchedule() === null
                && ($job->getArgs()['channel'] ?? null) === 'mail'
                && ($job->getArgs()['notifiableId'] ?? null) === 'user-99',
        );

        $jobEntity = $queue->dequeue('emails');
        self::assertInstanceOf(JobEntity::class, $jobEntity);

        $processor = new JobProcessor($queue, $dispatcher);
        self::assertTrue($processor->processJob($jobEntity, 'emails'));

        $mailer->assertSentTimes(1);
        $mailer->assertSentTo('diogo@neo.test');
        self::assertSame('Confirmação Pedido #55', $mailer->sent()[0]['subject']);
        $dispatcher->assertDispatchedTimes(NotificationSent::class, 1);
    }

    public function testShouldQueueWithDelayUsesScheduleJobAndSendNowBypassesQueue(): void
    {
        $mailer = new FakeMailer();
        $queue = new FakeQueue();
        $notifier = new Notifier(
            channels: ['mail' => new MailChannel($mailer)],
            queue: $queue,
        );

        $notifiable = new QueueTestNotifiable('user-77', ['mail' => 'ana@neo.test']);
        $delayed = new DelayedQueuedNotification('Boas-vindas', delay: 120);

        $notifier->send($notifiable, $delayed);

        $mailer->assertNothingSent();
        $queue->assertPushed(
            SendNotificationJob::class,
            static fn (JobEntity $job, string $queueName): bool => $queueName === 'reminders'
                && $job->getSchedule() !== null
                && $job->getSchedule()->getTimestamp() > time(),
        );

        $jobEntity = $queue->dequeue('reminders');
        self::assertInstanceOf(JobEntity::class, $jobEntity);

        SendNotificationJob::setNotifierResolver(static fn (): Notifier => $notifier);
        $args = $jobEntity->getArgs();
        $job = new SendNotificationJob(
            notificationClass: $args['notificationClass'],
            notificationPayload: $args['notificationPayload'],
            notifiableId: $args['notifiableId'],
            notifiableRoutes: $args['notifiableRoutes'],
            channel: $args['channel'],
        );
        $job->handle();

        $mailer->assertSentTimes(1);
        $mailer->assertSentTo('ana@neo.test');
        self::assertSame('Boas-vindas', $mailer->sent()[0]['subject']);

        // sendNow deve executar diretamente sem enfileirar
        $notifier->sendNow($notifiable, $delayed);
        $mailer->assertSentTimes(2);
        $queue->assertNothingPushed();
    }

    public function testSendNotificationJobThrowsWhenNotifierResolverIsMissing(): void
    {
        $job = new SendNotificationJob(
            notificationClass: ImmediateQueuedNotification::class,
            notificationPayload: ['title' => 'X'],
            notifiableId: 'user-1',
            notifiableRoutes: ['mail' => 'u@neo.test'],
            channel: 'mail',
        );

        $this->expectException(NotificationException::class);
        $this->expectExceptionMessage('No notifier resolver configured');
        $job->handle();
    }

    public function testFakeNotifierRecordsAndAssertsNotifications(): void
    {
        $fake = new FakeNotifier();
        $fake->assertNothingSent();

        $alice = new QueueTestNotifiable('alice', ['mail' => 'alice@neo.test']);
        $bob = new QueueTestNotifiable('bob', ['mail' => 'bob@neo.test']);
        $queuedNotification = new ImmediateQueuedNotification('Fatura');
        $syncNotification = new SyncTestNotification();

        $fake->send($alice, $queuedNotification);
        $fake->sendNow($alice, $syncNotification, ['database']);

        self::assertCount(2, $fake->sent());
        self::assertTrue($fake->sent()[0]['queued']);
        self::assertFalse($fake->sent()[1]['queued']);
        self::assertSame(['database'], $fake->sent()[1]['channels']);

        $fake->assertSentTo($alice, ImmediateQueuedNotification::class);
        $fake->assertSentTo(
            'alice',
            ImmediateQueuedNotification::class,
            static fn (NotificationInterface $n, array $channels): bool => $channels === ['mail']
                && $n instanceof ImmediateQueuedNotification,
        );
        $fake->assertNotSentTo($bob, ImmediateQueuedNotification::class);
        $fake->assertSentTimes(ImmediateQueuedNotification::class, 1);
        $fake->assertSentTimes(2);

        $failedAsExpected = false;
        try {
            $fake->assertSentTo($bob, ImmediateQueuedNotification::class);
        } catch (AssertionFailedError) {
            $failedAsExpected = true;
        }
        self::assertTrue($failedAsExpected);

        $fake->reset();
        $fake->assertNothingSent();
    }
}

final class QueueTestNotifiable implements NotifiableInterface
{
    /**
     * @param array<string,mixed> $routes
     */
    public function __construct(
        private readonly string $id,
        private readonly array $routes = [],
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
}

final class ImmediateQueuedNotification implements ShouldQueueInterface
{
    public function __construct(
        private readonly string $title,
    ) {
    }

    public function via(NotifiableInterface $notifiable): array
    {
        return ['mail'];
    }

    public function queueName(): string
    {
        return 'emails';
    }

    public function delaySeconds(): ?int
    {
        return null;
    }

    public function toQueuePayload(): array
    {
        return ['title' => $this->title];
    }

    public function toMail(NotifiableInterface $notifiable): MailMessage
    {
        return MailMessage::text('Confirmação ' . $this->title, 'Conteúdo');
    }
}

final class DelayedQueuedNotification implements ShouldQueueInterface
{
    public function __construct(
        private readonly string $subject,
        private readonly int $delay,
    ) {
    }

    public function via(NotifiableInterface $notifiable): array
    {
        return ['mail'];
    }

    public function queueName(): string
    {
        return 'reminders';
    }

    public function delaySeconds(): ?int
    {
        return $this->delay;
    }

    public function toQueuePayload(): array
    {
        return ['subject' => $this->subject, 'delay' => $this->delay];
    }

    /**
     * @param array<string,mixed> $payload
     */
    public static function fromQueuePayload(array $payload): self
    {
        return new self(
            subject: (string) ($payload['subject'] ?? ''),
            delay: (int) ($payload['delay'] ?? 0),
        );
    }

    public function toMail(NotifiableInterface $notifiable): MailMessage
    {
        return MailMessage::text($this->subject, 'Lembrete agendado');
    }
}

final class SyncTestNotification implements NotificationInterface
{
    public function via(NotifiableInterface $notifiable): array
    {
        return ['mail', 'database'];
    }
}
