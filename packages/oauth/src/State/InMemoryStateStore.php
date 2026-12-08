<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\State;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\OAuth\Exceptions\InvalidStateException;
use NeoFramework\OAuth\StateStoreInterface;

/** Store de state em memória com expiração via ClockInterface e consumo de uso único. */
final class InMemoryStateStore implements StateStoreInterface
{
    /** @var array<string, array{state: string, codeVerifier: ?string, nonce: ?string, expiresAt: int}> */
    private array $entries = [];

    public function __construct(private readonly ClockInterface $clock = new SystemClock())
    {
    }

    public function issue(
        string $state,
        #[\SensitiveParameter] ?string $codeVerifier = null,
        ?string $nonce = null,
        int $ttlSeconds = 600,
    ): string {
        if ($state === '') {
            throw new InvalidArgumentException('OAuth state cannot be empty.');
        }

        if ($ttlSeconds < 1) {
            throw new InvalidArgumentException('OAuth state TTL must be at least 1 second.');
        }

        $this->purgeExpired();

        $this->entries[$state] = [
            'state' => $state,
            'codeVerifier' => $codeVerifier,
            'nonce' => $nonce,
            'expiresAt' => $this->clock->now() + $ttlSeconds,
        ];

        return $state;
    }

    public function consume(string $tokenOrState): array
    {
        $this->purgeExpired();

        if ($tokenOrState === '' || !isset($this->entries[$tokenOrState])) {
            throw new InvalidStateException('OAuth state is invalid, expired, or has already been consumed.');
        }

        $entry = $this->entries[$tokenOrState];
        unset($this->entries[$tokenOrState]);

        if ($entry['expiresAt'] <= $this->clock->now()) {
            throw new InvalidStateException('OAuth state has expired.');
        }

        return [
            'state' => $entry['state'],
            'codeVerifier' => $entry['codeVerifier'],
            'nonce' => $entry['nonce'],
        ];
    }

    private function purgeExpired(): void
    {
        $now = $this->clock->now();

        foreach ($this->entries as $key => $entry) {
            if ($entry['expiresAt'] <= $now) {
                unset($this->entries[$key]);
            }
        }
    }
}
