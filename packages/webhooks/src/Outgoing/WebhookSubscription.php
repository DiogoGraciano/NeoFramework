<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

use InvalidArgumentException;
use SensitiveParameter;

final readonly class WebhookSubscription
{
    /**
     * @param list<string> $events
     * @param array<string, string> $headers
     */
    public function __construct(
        public string $id,
        public string $url,
        #[SensitiveParameter] public string $secret,
        public array $events = ['*'],
        public bool $active = true,
        public array $headers = [],
    ) {
        if ($this->id === '') {
            throw new InvalidArgumentException('Subscription ID cannot be empty.');
        }

        if ($this->url === '' || filter_var($this->url, FILTER_VALIDATE_URL) === false) {
            throw new InvalidArgumentException("Invalid webhook subscription URL: '{$this->url}'.");
        }

        $scheme = strtolower((string) parse_url($this->url, PHP_URL_SCHEME));
        if (!in_array($scheme, ['http', 'https'], true)) {
            throw new InvalidArgumentException("Webhook subscription URL must use http or https: '{$this->url}'.");
        }

        if ($this->secret === '') {
            throw new InvalidArgumentException('Subscription signing secret cannot be empty.');
        }
    }

    public function subscribesTo(string $event): bool
    {
        if (!$this->active || $event === '') {
            return false;
        }

        foreach ($this->events as $pattern) {
            if ($pattern === '*' || $pattern === $event) {
                return true;
            }

            if (str_contains($pattern, '*')) {
                $regex = '#^' . str_replace('\*', '.*', preg_quote($pattern, '#')) . '$#';
                if (preg_match($regex, $event) === 1) {
                    return true;
                }
            }
        }

        return false;
    }
}
