<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Messages;

/** Mensagem imutável para persistência de notificações em banco de dados. */
final readonly class DatabaseMessage
{
    /**
     * @param array<string,mixed> $data
     */
    public function __construct(
        public string $type,
        public array $data = [],
        public ?string $id = null,
    ) {
    }
}
