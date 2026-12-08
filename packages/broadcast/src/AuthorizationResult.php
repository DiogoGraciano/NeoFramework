<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

/** Resultado estruturado da autorização de assinatura em um canal. */
final readonly class AuthorizationResult
{
    /**
     * @param array<string, string> $params
     * @param array<string, mixed>  $memberInfo
     */
    public function __construct(
        public bool $authorized,
        public Channel $channel,
        public array $params = [],
        public array $memberInfo = [],
        public ?string $reason = null,
    ) {
    }
}
