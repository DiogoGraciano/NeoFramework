<?php
declare(strict_types=1);

namespace NeoFramework\Workflow\Exceptions;

use RuntimeException;

/** Exceção base para falhas de definição, armazenamento de estado ou transição no workflow. */
class WorkflowException extends RuntimeException
{
}
