<?php
declare(strict_types=1);

namespace NeoFramework\Lock\Exceptions;

use Throwable;

/** Lançada quando não é possível adquirir o lock solicitado. */
final class LockAcquisitionException extends LockException
{
    public static function forKey(string $key, ?Throwable $previous = null): self
    {
        return new self("Could not acquire lock for key \"{$key}\".", 0, $previous);
    }
}
