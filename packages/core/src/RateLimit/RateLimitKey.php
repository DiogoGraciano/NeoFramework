<?php
declare(strict_types=1);

namespace NeoFramework\Core\RateLimit;

use NeoFramework\Core\Auth\AuthContext;
use NeoFramework\Core\Config;
use NeoFramework\Core\Config\HttpConfig;
use Psr\Http\Message\ServerRequestInterface;

enum RateLimitKey: string
{
    case Ip = 'ip';
    case User = 'user';
    case UserOrIp = 'user_or_ip';

    /**
     * Resolve o IP do cliente. `X-Forwarded-For` só é aceito quando o
     * `REMOTE_ADDR` imediato consta em `http.trusted_proxies`.
     */
    public static function clientIp(ServerRequestInterface $request): string
    {
        $remote = $request->getServerParams()['REMOTE_ADDR'] ?? '';
        $remote = is_string($remote) ? trim($remote) : '';

        if ($remote !== '') {
            $trusted = HttpConfig::from(Config::repository())->trustedProxies;
            if ($trusted !== [] && in_array($remote, $trusted, true)) {
                $forwarded = $request->getHeaderLine('X-Forwarded-For');
                if ($forwarded !== '') {
                    $hops = array_values(array_filter(array_map('trim', explode(',', $forwarded)), static fn (string $hop): bool => $hop !== ''));
                    for ($i = count($hops) - 1; $i >= 0; $i--) {
                        if (!in_array($hops[$i], $trusted, true) && filter_var($hops[$i], FILTER_VALIDATE_IP) !== false) {
                            return $hops[$i];
                        }
                    }
                    if (isset($hops[0]) && filter_var($hops[0], FILTER_VALIDATE_IP) !== false) {
                        return $hops[0];
                    }
                }
            }

            return $remote;
        }

        return 'unknown';
    }

    public function valueFor(ServerRequestInterface $request): string
    {
        $user = AuthContext::current()->identity?->id();
        $ip = self::clientIp($request);

        return match ($this) {
            self::Ip => 'ip:' . $ip,
            self::User => 'user:' . ($user ?? 'anonymous'),
            self::UserOrIp => $user === null ? 'ip:' . $ip : 'user:' . $user,
        };
    }
}
