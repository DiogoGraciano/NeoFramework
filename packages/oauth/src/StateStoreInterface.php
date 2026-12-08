<?php
declare(strict_types=1);

namespace NeoFramework\OAuth;

use NeoFramework\OAuth\Exceptions\InvalidStateException;

/** Contrato de emissão e consumo único de state, code_verifier PKCE e nonce OIDC. */
interface StateStoreInterface
{
    public function issue(
        string $state,
        #[\SensitiveParameter] ?string $codeVerifier = null,
        ?string $nonce = null,
        int $ttlSeconds = 600,
    ): string;

    /**
     * @throws InvalidStateException
     *
     * @return array{state: string, codeVerifier: ?string, nonce: ?string}
     */
    public function consume(string $tokenOrState): array;
}
