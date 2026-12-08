<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Channels;

use NeoFramework\Notifications\Messages\SmsMessage;

/** Contrato de transporte para entrega efetiva de mensagens SMS. */
interface SmsTransportInterface
{
    public function send(SmsMessage $message): void;
}
