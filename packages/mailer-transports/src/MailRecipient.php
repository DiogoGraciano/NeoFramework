<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use InvalidArgumentException;

/**
 * Representa um destinatário ou remetente de e-mail normalizado.
 */
final readonly class MailRecipient
{
    public string $email;
    public string $name;

    public function __construct(string $email, string $name = '')
    {
        $trimmedEmail = trim($email);
        $trimmedName = trim($name);

        if ($trimmedEmail === '') {
            throw new InvalidArgumentException('Recipient e-mail address must not be empty.');
        }

        if (strpbrk($trimmedEmail, "\r\n\0") !== false || strpbrk($trimmedName, "\r\n\0") !== false) {
            throw new InvalidArgumentException('Recipient e-mail and name must not contain line breaks or null bytes.');
        }

        $this->email = $trimmedEmail;
        $this->name = $trimmedName;
    }

    /**
     * Formata o endereço como `"Nome <email>"` quando há nome, ou apenas `"email"`.
     */
    public function formatted(): string
    {
        if ($this->name === '') {
            return $this->email;
        }

        return sprintf('%s <%s>', $this->name, $this->email);
    }
}
