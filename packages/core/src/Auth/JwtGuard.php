<?php
declare(strict_types=1);

namespace NeoFramework\Core\Auth;

use NeoFramework\Core\Events\Events;
use NeoFramework\Core\Events\UserAuthenticated;
use NeoFramework\Core\Events\UserLoggedOut;
use Psr\Http\Message\ServerRequestInterface;

/**
 * Optional JWT guard for Bearer authentication.
 *
 * By default resolves the identity through UserProviderInterface; when
 * $statelessIdentity is enabled, builds a SimpleIdentity directly from the
 * verified JWT subject and roles claims without hitting storage.
 */
final readonly class JwtGuard implements GuardInterface
{
    public function __construct(
        private JwtService $jwt,
        private ?UserProviderInterface $users = null,
        private string $guardName = 'jwt',
        private bool $statelessIdentity = false,
        private ?TokenRepositoryInterface $revokedTokens = null,
        private int $defaultTtlSeconds = 3600,
    ) {
    }

    public function name(): string
    {
        return $this->guardName;
    }

    public function authenticate(ServerRequestInterface $request): ?IdentityInterface
    {
        if (preg_match('/^Bearer\s+(\S+)$/i', trim($request->getHeaderLine('Authorization')), $matches) !== 1) {
            return null;
        }

        $rawToken = $matches[1];

        try {
            $decoded = $this->jwt->decode($rawToken);
        } catch (JwtException) {
            return null;
        }

        if ($this->revokedTokens !== null) {
            $revocationKey = $this->revocationHash($rawToken, $decoded);
            $record = $this->revokedTokens->findByHash($revocationKey);
            if ($record !== null && $record->revokedAt !== null) {
                return null;
            }
        }

        $subject = $decoded->subject();
        if ($subject === null) {
            return null;
        }

        $identity = $this->statelessIdentity || $this->users === null
            ? new SimpleIdentity($subject)
            : $this->users->findById($subject);

        if ($identity === null) {
            return null;
        }

        AuthContext::set($identity, $this->guardName, $decoded->scopes());
        Events::dispatch(new UserAuthenticated($identity, $this->guardName));

        return $identity;
    }

    /**
     * @param list<string>         $scopes
     * @param array<string, mixed> $claims
     *
     * @return array{token:string, expiresAt:\DateTimeImmutable}
     */
    public function issue(
        IdentityInterface $identity,
        ?int $ttlSeconds = null,
        array $scopes = [],
        array $claims = [],
    ): array {
        $ttl = $ttlSeconds ?? $this->defaultTtlSeconds;
        $token = $this->jwt->encode($identity->id(), $ttl, $scopes, $claims);
        $expiresAt = (new \DateTimeImmutable())->setTimestamp($this->jwt->now() + $ttl);

        return ['token' => $token, 'expiresAt' => $expiresAt];
    }

    /**
     * Revokes a JWT by recording its revocation digest in the configured TokenRepositoryInterface.
     */
    public function revoke(string $rawToken): void
    {
        if ($this->revokedTokens === null) {
            throw new \LogicException('JwtGuard requires a TokenRepositoryInterface to revoke JWT tokens.');
        }

        $decoded = $this->jwt->decode($rawToken);
        $now = (new \DateTimeImmutable())->setTimestamp($this->jwt->now());
        $expiresAt = $decoded->expiresAt() ?? $now;
        $subject = $decoded->subject() ?? '';
        $hash = $this->revocationHash($rawToken, $decoded);

        $this->revokedTokens->save(new AccessToken($hash, $subject, $expiresAt, $decoded->scopes(), $now));

        $identity = $this->users !== null && !$this->statelessIdentity && $subject !== ''
            ? $this->users->findById($subject)
            : ($subject !== '' ? new SimpleIdentity($subject) : null);
        Events::dispatch(new UserLoggedOut($identity, $this->guardName));
    }

    private function revocationHash(string $rawToken, JwtToken $decoded): string
    {
        $jti = $decoded->id();

        return hash('sha256', $jti !== null ? 'jwt:jti:' . $jti : 'jwt:raw:' . $rawToken);
    }
}
