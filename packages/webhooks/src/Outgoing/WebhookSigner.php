<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Outgoing;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\Core\Support\Id;
use SensitiveParameter;

final readonly class WebhookSigner
{
    public function __construct(
        private string $algorithm = 'sha256',
        private ClockInterface $clock = new SystemClock(),
    ) {
        if (!in_array($this->algorithm, ['sha256', 'sha512'], true)) {
            throw new InvalidArgumentException("Unsupported HMAC algorithm: '{$this->algorithm}'.");
        }
    }

    /**
     * @return array{
     *     X-Webhook-Id: string,
     *     X-Webhook-Timestamp: string,
     *     X-Webhook-Signature: string,
     * }
     */
    public function sign(
        string $rawBody,
        #[SensitiveParameter] string $secret,
        ?string $deliveryId = null,
        ?int $timestamp = null,
    ): array {
        if ($secret === '') {
            throw new InvalidArgumentException('Webhook signing secret cannot be empty.');
        }

        $id = $deliveryId !== null && $deliveryId !== '' ? $deliveryId : Id::randomHex(16);
        $ts = $timestamp ?? $this->clock->now();
        $signature = hash_hmac($this->algorithm, $ts . '.' . $rawBody, $secret);

        return [
            'X-Webhook-Id' => $id,
            'X-Webhook-Timestamp' => (string) $ts,
            'X-Webhook-Signature' => sprintf('t=%d,v1=%s', $ts, $signature),
        ];
    }
}
