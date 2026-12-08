<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast;

use Closure;
use InvalidArgumentException;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyRegistry;

/**
 * Autorizador de canais por padrões parametrizados (ex.: `orders.{orderId}`)
 * com suporte a callbacks diretos e integração com `PolicyRegistry`.
 */
final class ChannelAuthorizer
{
    /**
     * @var list<array{
     *     pattern: string,
     *     regex: string,
     *     hasPrefix: bool,
     *     handler: Closure(IdentityInterface, array<string, string>, Channel): (bool|array<string, mixed>)
     * }>
     */
    private array $routes = [];

    public function __construct(private readonly bool $allowUnmatchedPublic = false)
    {
    }

    /**
     * Registra uma regra de autorização por callback `(IdentityInterface $identity, array $params): bool|array`.
     *
     * @param callable(IdentityInterface, array<string, string>): (bool|array<string, mixed>) $callback
     */
    public function channel(string $pattern, callable $callback): self
    {
        [$regex, $hasPrefix] = self::compilePattern($pattern);

        $this->routes[] = [
            'pattern' => $pattern,
            'regex' => $regex,
            'hasPrefix' => $hasPrefix,
            'handler' => static fn (IdentityInterface $identity, array $params, Channel $channel): bool|array => $callback($identity, $params),
        ];

        return $this;
    }

    /**
     * Registra uma regra de autorização delegando para uma ability no `PolicyRegistry`.
     *
     * @param (callable(array<string, string>, Channel): mixed)|null $subjectResolver
     * @param (callable(IdentityInterface, array<string, string>): array<string, mixed>)|null $presenceInfoResolver
     */
    public function authorizeWithPolicy(
        string $pattern,
        string $ability,
        PolicyRegistry $policies,
        ?callable $subjectResolver = null,
        ?callable $presenceInfoResolver = null,
    ): self {
        if ($ability === '' || trim($ability) === '') {
            throw new InvalidArgumentException('Policy ability cannot be empty.');
        }

        [$regex, $hasPrefix] = self::compilePattern($pattern);

        $this->routes[] = [
            'pattern' => $pattern,
            'regex' => $regex,
            'hasPrefix' => $hasPrefix,
            'handler' => static function (IdentityInterface $identity, array $params, Channel $channel) use (
                $ability,
                $policies,
                $subjectResolver,
                $presenceInfoResolver,
            ): bool|array {
                $subject = $subjectResolver !== null
                    ? $subjectResolver($params, $channel)
                    : ($params !== [] ? $params : null);

                if (!$policies->allows($ability, $identity, $subject)) {
                    return false;
                }

                if ($presenceInfoResolver !== null) {
                    return $presenceInfoResolver($identity, $params);
                }

                if ($channel->isPresence()) {
                    return ['id' => $identity->id()];
                }

                return true;
            },
        ];

        return $this;
    }

    public function check(string $channelName, ?IdentityInterface $identity): AuthorizationResult
    {
        $channel = Channel::parse($channelName);

        foreach ($this->routes as $route) {
            $candidate = $route['hasPrefix'] ? $channel->name : $channel->baseName();
            if (preg_match($route['regex'], $candidate, $matches) !== 1) {
                continue;
            }

            /** @var array<string, string> $params */
            $params = [];
            foreach ($matches as $key => $value) {
                if (is_string($key)) {
                    $params[$key] = $value;
                }
            }

            if ($identity === null) {
                return new AuthorizationResult(
                    authorized: false,
                    channel: $channel,
                    params: $params,
                    reason: 'Authentication is required to access this channel.',
                );
            }

            $decision = ($route['handler'])($identity, $params, $channel);

            if (is_array($decision)) {
                return new AuthorizationResult(
                    authorized: true,
                    channel: $channel,
                    params: $params,
                    memberInfo: $decision,
                );
            }

            if ($decision === true) {
                return new AuthorizationResult(
                    authorized: true,
                    channel: $channel,
                    params: $params,
                );
            }

            return new AuthorizationResult(
                authorized: false,
                channel: $channel,
                params: $params,
                reason: "Authorization denied for channel '{$channel->name}'.",
            );
        }

        if ($this->allowUnmatchedPublic && $channel->isPublic()) {
            return new AuthorizationResult(authorized: true, channel: $channel);
        }

        return new AuthorizationResult(
            authorized: false,
            channel: $channel,
            reason: "No authorization rule matched channel '{$channel->name}'.",
        );
    }

    public function authorize(string $channelName, ?IdentityInterface $identity): AuthorizationResult
    {
        $result = $this->check($channelName, $identity);
        if (!$result->authorized) {
            throw new BroadcastException($result->reason ?? "Authorization denied for channel '{$channelName}'.");
        }

        return $result;
    }

    public function allows(string $channelName, ?IdentityInterface $identity): bool
    {
        return $this->check($channelName, $identity)->authorized;
    }

    /**
     * @return array{0: string, 1: bool}
     */
    private static function compilePattern(string $pattern): array
    {
        if ($pattern === '' || trim($pattern) === '' || preg_match('/[\r\n]/', $pattern) === 1) {
            throw new InvalidArgumentException('Channel pattern cannot be empty or contain line breaks.');
        }

        $hasPrefix = str_starts_with($pattern, 'private-') || str_starts_with($pattern, 'presence-');
        $parts = preg_split('/(\{[a-zA-Z_][a-zA-Z0-9_]*\})/', $pattern, -1, PREG_SPLIT_DELIM_CAPTURE);
        if ($parts === false) {
            throw new InvalidArgumentException("Invalid channel pattern '{$pattern}'.");
        }

        $regex = '';
        /** @var array<string, true> $seenParams */
        $seenParams = [];

        foreach ($parts as $part) {
            if ($part === '') {
                continue;
            }

            if (str_starts_with($part, '{') && str_ends_with($part, '}')) {
                $paramName = substr($part, 1, -1);
                if (isset($seenParams[$paramName])) {
                    throw new InvalidArgumentException("Duplicate parameter '{$paramName}' in channel pattern '{$pattern}'.");
                }
                $seenParams[$paramName] = true;
                $regex .= '(?P<' . $paramName . '>[^./]+?)';
                continue;
            }

            if (str_contains($part, '{') || str_contains($part, '}')) {
                throw new InvalidArgumentException("Malformed parameter placeholder in channel pattern '{$pattern}'.");
            }

            $regex .= preg_quote($part, '#');
        }

        return ['#^' . $regex . '$#', $hasPrefix];
    }
}
