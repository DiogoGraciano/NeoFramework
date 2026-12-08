<?php
declare(strict_types=1);

namespace NeoFramework\Webhooks\Incoming;

use NeoFramework\Webhooks\Exceptions\InvalidSignatureException;
use Psr\Http\Message\ServerRequestInterface;
use SensitiveParameter;

interface SignatureVerifierInterface
{
    /**
     * @throws InvalidSignatureException
     */
    public function verify(ServerRequestInterface $request, string $rawBody, #[SensitiveParameter] string $secret): void;
}
