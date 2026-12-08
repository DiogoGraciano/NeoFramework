<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Messages;

/** Mensagem imutável para entrega via canal de e-mail. */
final readonly class MailMessage
{
    /**
     * @param list<string> $cc
     * @param list<string> $bcc
     */
    public function __construct(
        public string $subject,
        public string $body,
        public bool $isHtml = false,
        public ?string $fromEmail = null,
        public string $fromName = 'Site',
        public array $cc = [],
        public array $bcc = [],
    ) {
    }

    /**
     * @param list<string> $cc
     * @param list<string> $bcc
     */
    public static function text(
        string $subject,
        string $body,
        ?string $fromEmail = null,
        string $fromName = 'Site',
        array $cc = [],
        array $bcc = [],
    ): self {
        return new self($subject, $body, false, $fromEmail, $fromName, $cc, $bcc);
    }

    /**
     * @param list<string> $cc
     * @param list<string> $bcc
     */
    public static function html(
        string $subject,
        string $body,
        ?string $fromEmail = null,
        string $fromName = 'Site',
        array $cc = [],
        array $bcc = [],
    ): self {
        return new self($subject, $body, true, $fromEmail, $fromName, $cc, $bcc);
    }

    public function from(string $email, string $name = 'Site'): self
    {
        return new self(
            subject: $this->subject,
            body: $this->body,
            isHtml: $this->isHtml,
            fromEmail: $email,
            fromName: $name,
            cc: $this->cc,
            bcc: $this->bcc,
        );
    }

    public function withCc(string ...$emails): self
    {
        return new self(
            subject: $this->subject,
            body: $this->body,
            isHtml: $this->isHtml,
            fromEmail: $this->fromEmail,
            fromName: $this->fromName,
            cc: [...$this->cc, ...array_values($emails)],
            bcc: $this->bcc,
        );
    }

    public function withBcc(string ...$emails): self
    {
        return new self(
            subject: $this->subject,
            body: $this->body,
            isHtml: $this->isHtml,
            fromEmail: $this->fromEmail,
            fromName: $this->fromName,
            cc: $this->cc,
            bcc: [...$this->bcc, ...array_values($emails)],
        );
    }
}
