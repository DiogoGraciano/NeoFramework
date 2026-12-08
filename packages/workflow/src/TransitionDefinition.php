<?php
declare(strict_types=1);

namespace NeoFramework\Workflow;

use Closure;
use InvalidArgumentException;
use NeoFramework\Core\Auth\IdentityInterface;
use ReflectionFunction;
use ReflectionNamedType;
use ReflectionParameter;
use ReflectionUnionType;

/** Definição imutável de uma transição entre estados do workflow. */
final readonly class TransitionDefinition
{
    /** @var list<string> */
    public array $from;

    public ?Closure $guard;

    /**
     * @param list<string> $from
     */
    public function __construct(
        public string $name,
        array $from,
        public string $to,
        public ?string $ability = null,
        ?callable $guard = null,
    ) {
        if ($name === '') {
            throw new InvalidArgumentException('Transition name cannot be empty.');
        }

        if ($from === []) {
            throw new InvalidArgumentException("Transition '{$name}' must define at least one source place.");
        }

        foreach ($from as $place) {
            if ($place === '') {
                throw new InvalidArgumentException("Transition '{$name}' cannot contain an empty source place.");
            }
        }

        if ($to === '') {
            throw new InvalidArgumentException("Transition '{$name}' destination place cannot be empty.");
        }

        $this->from = array_values(array_unique($from));
        $this->guard = $guard !== null ? Closure::fromCallable($guard) : null;
    }

    /**
     * @param array<string,mixed> $context
     */
    public function allowsByGuard(object $subject, ?IdentityInterface $identity = null, array $context = []): bool
    {
        if ($this->guard === null) {
            return true;
        }

        return self::invokeGuard($this->guard, $subject, $identity, $context);
    }

    /**
     * @param array<string,mixed> $context
     */
    public static function invokeGuard(
        Closure $guard,
        object $subject,
        ?IdentityInterface $identity = null,
        array $context = [],
    ): bool {
        $params = (new ReflectionFunction($guard))->getParameters();
        if ($params === []) {
            return (bool) $guard();
        }

        if (count($params) === 1) {
            if (self::parameterAcceptsType($params[0], 'array')) {
                return (bool) $guard($context);
            }

            if (self::parameterAcceptsType($params[0], IdentityInterface::class)) {
                return (bool) $guard($identity);
            }

            return (bool) $guard($subject);
        }

        if (self::parameterAcceptsType($params[1], 'array')) {
            return (bool) $guard($subject, $context, $identity);
        }

        return (bool) $guard($subject, $identity, $context);
    }

    private static function parameterAcceptsType(ReflectionParameter $parameter, string $expectedType): bool
    {
        $type = $parameter->getType();
        if ($type instanceof ReflectionNamedType) {
            return $type->getName() === $expectedType;
        }

        if ($type instanceof ReflectionUnionType) {
            foreach ($type->getTypes() as $member) {
                if ($member instanceof ReflectionNamedType && $member->getName() === $expectedType) {
                    return true;
                }
            }
        }

        return false;
    }
}
