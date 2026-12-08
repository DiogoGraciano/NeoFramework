<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports\Tests;

use InvalidArgumentException;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Core\Mail\MailerInterface;
use NeoFramework\MailerTransports\FailoverMailer;
use NeoFramework\MailerTransports\RoundRobinMailer;
use NeoFramework\MailerTransports\TransportException;
use PHPUnit\Framework\TestCase;
use Throwable;

final class SpyTransportMailer implements MailerInterface, ResettableInterface
{
    /** @var list<array{to:list<mixed>,cc:list<mixed>,bcc:list<mixed>,from:?array{0:string,1:string},subject:string,body:string,isHtml:bool}> */
    public array $attempts = [];

    /** @var list<mixed> */
    public array $to = [];

    /** @var list<mixed> */
    public array $cc = [];

    /** @var list<mixed> */
    public array $bcc = [];

    /** @var array{0:string,1:string}|null */
    public ?array $from = null;

    public int $resetCount = 0;

    public function __construct(
        public readonly string $name,
        private readonly bool|Throwable $outcome = true,
    ) {}

    public function addEmail(...$emails): static
    {
        $this->to = [...$this->to, ...$emails];

        return $this;
    }

    public function addEmailCc(...$emails): static
    {
        $this->cc = [...$this->cc, ...$emails];

        return $this;
    }

    public function addEmailBcc(...$emails): static
    {
        $this->bcc = [...$this->bcc, ...$emails];

        return $this;
    }

    public function setFrom(string $email, string $nome = 'Site'): static
    {
        $this->from = [$email, $nome];

        return $this;
    }

    public function send(string $assunto, string $mensagem, bool $isHtml = false): bool
    {
        $this->attempts[] = [
            'to' => $this->to,
            'cc' => $this->cc,
            'bcc' => $this->bcc,
            'from' => $this->from,
            'subject' => $assunto,
            'body' => $mensagem,
            'isHtml' => $isHtml,
        ];

        try {
            if ($this->outcome instanceof Throwable) {
                throw $this->outcome;
            }

            return $this->outcome;
        } finally {
            $this->reset();
        }
    }

    public function reset(): void
    {
        $this->to = [];
        $this->cc = [];
        $this->bcc = [];
        $this->from = null;
        $this->resetCount++;
    }
}

final class ResilientMailersTest extends TestCase
{
    public function testFailoverUsesPrimaryWhenItSucceeds(): void
    {
        $primary = new SpyTransportMailer('primary', true);
        $secondary = new SpyTransportMailer('secondary', true);
        $failover = new FailoverMailer([$primary, $secondary]);

        self::assertInstanceOf(MailerInterface::class, $failover);
        self::assertInstanceOf(ResettableInterface::class, $failover);

        $result = $failover
            ->setFrom('from@example.com', 'App')
            ->addEmail(['alice@example.com', 'Alice'])
            ->addEmailCc('cc@example.com')
            ->addEmailBcc('bcc@example.com')
            ->send('Subject', '<p>Body</p>', true);

        self::assertTrue($result);
        self::assertCount(1, $primary->attempts);
        self::assertCount(0, $secondary->attempts);
        self::assertSame([['alice@example.com', 'Alice']], $primary->attempts[0]['to']);
        self::assertSame(['cc@example.com'], $primary->attempts[0]['cc']);
        self::assertSame(['bcc@example.com'], $primary->attempts[0]['bcc']);
        self::assertSame(['from@example.com', 'App'], $primary->attempts[0]['from']);
        self::assertTrue($primary->attempts[0]['isHtml']);
    }

    public function testFailoverFallsThroughWhenPrimaryThrowsOrReturnsFalse(): void
    {
        $primary = new SpyTransportMailer('primary', new TransportException('Resend outage', 503, 'Resend'));
        $secondary = new SpyTransportMailer('secondary', false);
        $tertiary = new SpyTransportMailer('tertiary', true);
        $failover = new FailoverMailer([$primary, $secondary, $tertiary]);

        $result = $failover
            ->setFrom('sender@example.com', 'Sender')
            ->addEmail('user@example.com')
            ->send('Alert', 'Body');

        self::assertTrue($result);
        self::assertCount(1, $primary->attempts);
        self::assertCount(1, $secondary->attempts);
        self::assertCount(1, $tertiary->attempts);
        self::assertSame(['user@example.com'], $tertiary->attempts[0]['to']);
        self::assertSame(['sender@example.com', 'Sender'], $tertiary->attempts[0]['from']);
    }

    public function testFailoverReturnsFalseAndResetsStateWhenAllTransportsFail(): void
    {
        $first = new SpyTransportMailer('first', new TransportException('Down'));
        $second = new SpyTransportMailer('second', false);
        $failover = new FailoverMailer([$first, $second]);

        $failed = $failover
            ->setFrom('leaked@example.com', 'Leaked')
            ->addEmail('leaked@example.com')
            ->addEmailCc('leaked-cc@example.com')
            ->addEmailBcc('leaked-bcc@example.com')
            ->send('Failed', 'Body 1');

        self::assertFalse($failed);
        self::assertSame([], $first->to);
        self::assertSame([], $second->to);

        // Próximo envio após falha total não pode herdar destinatários nem remetente
        $successMailer = new SpyTransportMailer('ok', true);
        $failoverWithFallback = new FailoverMailer([$first, $successMailer]);
        $failoverWithFallback
            ->addEmail('stale@example.com')
            ->setFrom('stale@example.com')
            ->reset();

        $failoverWithFallback
            ->addEmail('fresh@example.com')
            ->send('Fresh', 'Body 2');

        self::assertSame(['fresh@example.com'], $successMailer->attempts[0]['to']);
        self::assertSame([], $successMailer->attempts[0]['cc']);
        self::assertSame([], $successMailer->attempts[0]['bcc']);
        self::assertNull($successMailer->attempts[0]['from']);
    }

    public function testFailoverResetsBufferedStateAcrossSuccessfulCalls(): void
    {
        $primary = new SpyTransportMailer('primary', true);
        $failover = new FailoverMailer([$primary]);

        $failover
            ->setFrom('one@example.com', 'One')
            ->addEmail('one@example.com')
            ->addEmailCc('cc@example.com')
            ->addEmailBcc('bcc@example.com')
            ->send('First', 'Body 1');

        $failover
            ->addEmail('two@example.com')
            ->send('Second', 'Body 2');

        self::assertCount(2, $primary->attempts);
        self::assertSame(['two@example.com'], $primary->attempts[1]['to']);
        self::assertSame([], $primary->attempts[1]['cc']);
        self::assertSame([], $primary->attempts[1]['bcc']);
        self::assertNull($primary->attempts[1]['from']);
    }

    public function testRoundRobinDistributesLoadAcrossTransportsAndPersistsRotationAcrossResets(): void
    {
        $m1 = new SpyTransportMailer('m1', true);
        $m2 = new SpyTransportMailer('m2', true);
        $m3 = new SpyTransportMailer('m3', true);
        $roundRobin = new RoundRobinMailer([$m1, $m2, $m3]);

        self::assertInstanceOf(MailerInterface::class, $roundRobin);
        self::assertInstanceOf(ResettableInterface::class, $roundRobin);

        for ($i = 1; $i <= 6; $i++) {
            self::assertTrue($roundRobin->addEmail("user{$i}@example.com")->send("Msg {$i}", "Body {$i}"));
        }

        self::assertCount(2, $m1->attempts);
        self::assertCount(2, $m2->attempts);
        self::assertCount(2, $m3->attempts);
        self::assertSame(['user1@example.com'], $m1->attempts[0]['to']);
        self::assertSame(['user4@example.com'], $m1->attempts[1]['to']);
        self::assertSame(['user2@example.com'], $m2->attempts[0]['to']);
        self::assertSame(['user5@example.com'], $m2->attempts[1]['to']);
        self::assertSame(['user3@example.com'], $m3->attempts[0]['to']);
        self::assertSame(['user6@example.com'], $m3->attempts[1]['to']);
    }

    public function testRoundRobinFailsOverToNextTransportAndResetsState(): void
    {
        $m1 = new SpyTransportMailer('m1', true);
        $m2 = new SpyTransportMailer('m2', new TransportException('m2 down', 502));
        $m3 = new SpyTransportMailer('m3', true);

        $roundRobin = new RoundRobinMailer([$m1, $m2, $m3]);

        // Envio 1: começa em m1 -> sucesso
        self::assertTrue($roundRobin->setFrom('a@example.com', 'A')->addEmail('r1@example.com')->send('1', 'b1'));
        // Envio 2: começa em m2 (falha) -> faz failover para m3 -> sucesso
        self::assertTrue($roundRobin->addEmail('r2@example.com')->send('2', 'b2'));
        // Envio 3: começa em m3 -> sucesso (e não herda setFrom do envio 1!)
        self::assertTrue($roundRobin->addEmail('r3@example.com')->send('3', 'b3'));

        self::assertCount(1, $m1->attempts);
        self::assertCount(1, $m2->attempts);
        self::assertCount(2, $m3->attempts);

        self::assertSame(['r2@example.com'], $m3->attempts[0]['to']);
        self::assertNull($m3->attempts[0]['from']);
        self::assertSame(['r3@example.com'], $m3->attempts[1]['to']);
        self::assertNull($m3->attempts[1]['from']);
    }

    public function testRoundRobinReturnsFalseWhenAllTransportsFail(): void
    {
        $m1 = new SpyTransportMailer('m1', new TransportException('err1'));
        $m2 = new SpyTransportMailer('m2', false);

        $roundRobin = new RoundRobinMailer([$m1, $m2]);

        self::assertFalse($roundRobin->addEmail('user@example.com')->send('Subj', 'Body'));
        self::assertCount(1, $m1->attempts);
        self::assertCount(1, $m2->attempts);
    }

    public function testCompositeMailersRejectEmptyOrInvalidTransportLists(): void
    {
        try {
            new FailoverMailer([]);
            self::fail('Expected InvalidArgumentException for empty list.');
        } catch (InvalidArgumentException) {
        }

        $this->expectException(InvalidArgumentException::class);
        /** @phpstan-ignore-next-line */
        new RoundRobinMailer(['not-a-mailer']);
    }
}
