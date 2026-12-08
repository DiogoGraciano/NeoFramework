<?php
declare(strict_types=1);

namespace NeoFramework\MailerTransports;

use NeoFramework\Core\Mail\MailerInterface;

/**
 * Mailer resiliente que alterna o transport inicial em round-robin entre envios, com failover automático.
 */
final class RoundRobinMailer extends AbstractCompositeMailer
{
    private int $nextIndex = 0;

    /**
     * @return list<MailerInterface>
     */
    protected function orderedMailers(): array
    {
        $count = count($this->mailers);
        $start = $this->nextIndex;
        $this->nextIndex = ($this->nextIndex + 1) % $count;

        $ordered = [];
        for ($offset = 0; $offset < $count; $offset++) {
            $ordered[] = $this->mailers[($start + $offset) % $count];
        }

        return $ordered;
    }
}
