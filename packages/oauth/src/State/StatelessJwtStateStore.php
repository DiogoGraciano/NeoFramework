<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\State;

use InvalidArgumentException;
use NeoFramework\Core\Auth\JwtException;
use NeoFramework\Core\Auth\JwtService;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\OAuth\Exceptions\InvalidStateException;
use NeoFramework\OAuth\StateStoreInterface;

/** Store stateless que encapsula state, codeVerifier e nonce em um JWT assinado de curta duração. */
final readonly class StatelessJwtStateStore implements StateStoreInterface
{
    private const PURPOSE = 'oauth_state';

    public function __construct(private JwtService $jwt)
    {
    }

    public static function fromSecret(
        #[\SensitiveParameter] string $secret,
        ?ClockInterface $clock = null,
        string $algorithm = 'HS256',
    ): self {
        return new self(new JwtService(
            secret: $secret,
            algorithm: $algorithm,
            clock: $clock,
        ));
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

        $claims = ['purpose' => self::PURPOSE];

        if ($codeVerifier !== null && $codeVerifier !== '') {
            $claims['cv'] = $codeVerifier;
        }

        if ($nonce !== null && $nonce !== '') {
            $claims['nonce'] = $nonce;
        }

        return $this->jwt->encode($state, $ttlSeconds, [], $claims);
    }

    public function consume(string $tokenOrState): array
    {
        if ($tokenOrState === '') {
            throw new InvalidStateException('OAuth state token cannot be empty.');
        }

        try {
            $token = $this->jwt->decode($tokenOrState);
        } catch (JwtException $e) {
            throw new InvalidStateException('Invalid or expired OAuth state token: ' . $e->getMessage(), 0, $e);
        }

        if ($token->claim('purpose') !== self::PURPOSE) {
            throw new InvalidStateException('Invalid OAuth state token purpose.');
        }

        $state = $token->subject();
        if ($state === null) {
            throw new InvalidStateException('OAuth state token is missing subject.');
        }

        $cv = $token->claim('cv');
        $nonce = $token->claim('nonce');

        return [
            'state' => $state,
            'codeVerifier' => is_string($cv) && $cv !== '' ? $cv : null,
            'nonce' => is_string($nonce) && $nonce !== '' ? $nonce : null,
        ];
    }
}
