<?php
declare(strict_types=1);

namespace NeoFramework\OAuth;

use InvalidArgumentException;

/** Gerador e calculador de desafios PKCE (RFC 7636, método S256). */
final class Pkce
{
    private const UNRESERVED = 'ABCDEFGHIJKLMNOPQRSTUVWXYZabcdefghijklmnopqrstuvwxyz0123456789-._~';

    public static function generateVerifier(int $length = 64): string
    {
        if ($length < 43 || $length > 128) {
            throw new InvalidArgumentException('PKCE code_verifier length must be between 43 and 128 characters.');
        }

        $maxIndex = strlen(self::UNRESERVED) - 1;
        $verifier = '';

        for ($i = 0; $i < $length; $i++) {
            $verifier .= self::UNRESERVED[random_int(0, $maxIndex)];
        }

        return $verifier;
    }

    public static function challengeS256(#[\SensitiveParameter] string $verifier): string
    {
        if ($verifier === '') {
            throw new InvalidArgumentException('PKCE code_verifier cannot be empty.');
        }

        return rtrim(strtr(base64_encode(hash('sha256', $verifier, true)), '+/', '-_'), '=');
    }
}
