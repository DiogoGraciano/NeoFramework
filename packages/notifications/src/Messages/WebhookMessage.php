<?php
declare(strict_types=1);

namespace NeoFramework\Notifications\Messages;

/** Mensagem imutável para envio via webhooks HTTP (genérico, Slack, Discord e Telegram). */
final readonly class WebhookMessage
{
    /**
     * @param array<string,mixed> $payload
     * @param array<string,string> $headers
     */
    public function __construct(
        public string $url,
        public array $payload = [],
        public array $headers = [],
    ) {
    }

    /**
     * @param list<array<string,mixed>> $blocks
     */
    public static function slack(string $webhookUrl, string $text, array $blocks = []): self
    {
        $payload = ['text' => $text];
        if ($blocks !== []) {
            $payload['blocks'] = $blocks;
        }

        return new self($webhookUrl, $payload);
    }

    /**
     * @param list<array<string,mixed>> $embeds
     */
    public static function discord(string $webhookUrl, string $content, array $embeds = []): self
    {
        $payload = ['content' => $content];
        if ($embeds !== []) {
            $payload['embeds'] = $embeds;
        }

        return new self($webhookUrl, $payload);
    }

    public static function telegram(
        string $botToken,
        string $chatId,
        string $text,
        string $parseMode = 'HTML',
    ): self {
        return new self(
            url: sprintf('https://api.telegram.org/bot%s/sendMessage', $botToken),
            payload: [
                'chat_id' => $chatId,
                'text' => $text,
                'parse_mode' => $parseMode,
            ],
        );
    }

    /**
     * @param array<string,string> $headers
     */
    public function withHeaders(array $headers): self
    {
        return new self(
            url: $this->url,
            payload: $this->payload,
            headers: [...$this->headers, ...$headers],
        );
    }
}
