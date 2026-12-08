<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use InvalidArgumentException;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Core\Mail\MailerInterface;
use Throwable;

/**
 * Base compartilhada para mailers compostos (failover e round-robin) com isolamento de estado.
 */
abstract class AbstractCompositeMailer implements MailerInterface, ResettableInterface
{
    /** @var non-empty-list<MailerInterface> */
    protected readonly array $mailers;

    /** @var list<mixed> */
    private array $to = [];

    /** @var list<mixed> */
    private array $cc = [];

    /** @var list<mixed> */
    private array $bcc = [];

    /** @var array{0:string,1:string}|null */
    private ?array $from = null;

    /**
     * @param iterable<MailerInterface> $mailers
     */
    public function __construct(iterable $mailers)
    {
        $normalized = [];

        foreach ($mailers as $mailer) {
            if (!$mailer instanceof MailerInterface) {
                throw new InvalidArgumentException('Every transport must implement MailerInterface.');
            }

            $normalized[] = $mailer;
        }

        if ($normalized === []) {
            throw new InvalidArgumentException('At least one mailer transport must be provided.');
        }

        $this->mailers = $normalized;
    }

    public function addEmail(...$emails): static
    {
        if ($emails !== []) {
            $this->to = [...$this->to, ...$emails];
        }

        return $this;
    }

    public function addEmailCc(...$emails): static
    {
        if ($emails !== []) {
            $this->cc = [...$this->cc, ...$emails];
        }

        return $this;
    }

    public function addEmailBcc(...$emails): static
    {
        if ($emails !== []) {
            $this->bcc = [...$this->bcc, ...$emails];
        }

        return $this;
    }

    public function setFrom(string $email, string $nome = 'Site'): static
    {
        $this->from = [$email, $nome];

        return $this;
    }

    public function send(string $assunto, string $mensagem, bool $isHtml = false): bool
    {
        try {
            foreach ($this->orderedMailers() as $mailer) {
                try {
                    if ($this->dispatchTo($mailer, $assunto, $mensagem, $isHtml)) {
                        return true;
                    }
                } catch (Throwable) {
                    continue;
                }
            }

            return false;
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

        foreach ($this->mailers as $mailer) {
            if ($mailer instanceof ResettableInterface) {
                $mailer->reset();
            }
        }
    }

    /**
     * @return list<MailerInterface>
     */
    abstract protected function orderedMailers(): array;

    private function dispatchTo(MailerInterface $mailer, string $assunto, string $mensagem, bool $isHtml): bool
    {
        if ($mailer instanceof ResettableInterface) {
            $mailer->reset();
        }

        if ($this->from !== null) {
            $mailer->setFrom($this->from[0], $this->from[1]);
        }

        if ($this->to !== []) {
            $mailer->addEmail(...$this->to);
        }

        if ($this->cc !== []) {
            $mailer->addEmailCc(...$this->cc);
        }

        if ($this->bcc !== []) {
            $mailer->addEmailBcc(...$this->bcc);
        }

        return $mailer->send($assunto, $mensagem, $isHtml);
    }
}
