<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Messages;

/** Mensagem imutável para entrega via canal SMS. */
final readonly class SmsMessage
{
    public function __construct(
        public string $to,
        public string $content,
        public ?string $from = null,
    ) {
    }
}
