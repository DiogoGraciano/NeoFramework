<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Exceptions;

/** Exceção lançada quando o parâmetro state/nonce OAuth está inválido, expirado ou reutilizado. */
final class InvalidStateException extends OAuthException
{
}
