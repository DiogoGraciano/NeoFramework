<?php
declare(strict_types=1);

namespace NeoFramework\ClamAv;

use RuntimeException;

/**
 * Exceção lançada em falhas de comunicação, leitura ou resposta inválida do daemon ClamAV.
 */
class ClamAvException extends RuntimeException
{
}
