<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Messages;

/** Mensagem imutável para entrega via Web Push. */
final readonly class WebPushMessage
{
    /**
     * @param array<string,mixed> $data
     */
    public function __construct(
        public string $title,
        public string $body,
        public ?string $icon = null,
        public ?string $url = null,
        public array $data = [],
        public int $ttl = 3600,
    ) {
    }

    /**
     * @return array<string,mixed>
     */
    public function toArray(): array
    {
        $payload = [
            'title' => $this->title,
            'body' => $this->body,
        ];

        if ($this->icon !== null) {
            $payload['icon'] = $this->icon;
        }
        if ($this->url !== null) {
            $payload['url'] = $this->url;
        }
        if ($this->data !== []) {
            $payload['data'] = $this->data;
        }

        return $payload;
    }
}
