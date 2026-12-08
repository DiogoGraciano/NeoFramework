<?php
declare(strict_types=1);

namespace NeoFramework\QueueAmqp;

use RuntimeException;

/**
 * Exceção lançada em falhas de operação ou configuração no driver AMQP.
 */
class AmqpException extends RuntimeException
{
}
