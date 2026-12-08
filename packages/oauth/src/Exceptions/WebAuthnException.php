<?php
declare(strict_types=1);

namespace NeoFramework\OAuth\Exceptions;

use RuntimeException;

/** Exceção lançada quando a validação de registro ou autenticação WebAuthn falha. */
final class WebAuthnException extends RuntimeException
{
}
