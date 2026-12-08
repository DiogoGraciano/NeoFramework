<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use NeoFramework\Core\Mail\MailerInterface;

/**
 * Mailer resiliente que tenta transports em ordem fixa até o primeiro envio bem-sucedido.
 */
final class FailoverMailer extends AbstractCompositeMailer
{
    /**
     * @return list<MailerInterface>
     */
    protected function orderedMailers(): array
    {
        return $this->mailers;
    }
}
