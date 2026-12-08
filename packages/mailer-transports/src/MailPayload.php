<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

/**
 * Payload imutável e normalizado de uma mensagem pronta para envio via transport HTTP.
 */
final readonly class MailPayload
{
    /**
     * @param list<MailRecipient> $to
     * @param list<MailRecipient> $cc
     * @param list<MailRecipient> $bcc
     */
    public function __construct(
        public string $fromEmail,
        public string $fromName,
        public array $to,
        public array $cc,
        public array $bcc,
        public string $subject,
        public string $body,
        public bool $isHtml = false,
    ) {}

    /**
     * Retorna o remetente formatado como `"Nome <email>"` ou `"email"`.
     */
    public function formattedFrom(): string
    {
        return (new MailRecipient($this->fromEmail, $this->fromName))->formatted();
    }
}
