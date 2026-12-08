<?php
declare(strict_types=1);

namespace NeoFramework\HttpClient;

use InvalidArgumentException;
use NeoFramework\Core\RateLimit\ClockInterface;
use NeoFramework\Core\RateLimit\SystemClock;
use NeoFramework\HttpClient\Exceptions\CircuitOpenException;
use Psr\Cache\CacheItemPoolInterface;
use Psr\Http\Message\UriInterface;

/**
 * Circuit breaker por serviço com transições Closed -> Open -> HalfOpen -> Closed.
 *
 * Aceita armazenamento em memória (por instância) ou `CacheItemPoolInterface`
 * para compartilhar estado entre processos/requisições.
 */
final class CircuitBreaker
{
    /**
     * @var array<string,array{state:string,failures:list<int>,openedAt:?int,probeInFlight:bool}>
     */
    private array $records = [];

    public function __construct(
        private readonly int $failureThreshold = 5,
        private readonly int $cooldownSeconds = 30,
        private readonly int $windowSeconds = 60,
        private readonly ClockInterface $clock = new SystemClock(),
        private readonly ?CacheItemPoolInterface $cache = null,
        private readonly string $cachePrefix = 'neoframework_http_cb_',
    ) {
        if ($failureThreshold < 1) {
            throw new InvalidArgumentException('failureThreshold must be at least 1.');
        }

        if ($cooldownSeconds < 1) {
            throw new InvalidArgumentException('cooldownSeconds must be at least 1.');
        }

        if ($windowSeconds < 0) {
            throw new InvalidArgumentException('windowSeconds must be non-negative.');
        }

        if ($cachePrefix === '') {
            throw new InvalidArgumentException('cachePrefix must not be empty.');
        }
    }

    public static function serviceKeyForUri(UriInterface $uri): string
    {
        $host = strtolower(trim($uri->getHost()));

        return $host !== '' ? $host : 'default';
    }

    public function state(string $service): CircuitState
    {
        $record = $this->load($service);

        if ($record['state'] === CircuitState::Open->value && $record['openedAt'] !== null) {
            if (($this->clock->now() - $record['openedAt']) >= $this->cooldownSeconds) {
                return CircuitState::HalfOpen;
            }
        }

        return CircuitState::from($record['state']);
    }

    public function isOpen(string $service): bool
    {
        return $this->state($service) === CircuitState::Open;
    }

    public function allowRequest(string $service): bool
    {
        $now = $this->clock->now();
        $record = $this->load($service);

        if ($record['state'] === CircuitState::Closed->value) {
            return true;
        }

        if ($record['state'] === CircuitState::Open->value) {
            if ($record['openedAt'] !== null && ($now - $record['openedAt']) >= $this->cooldownSeconds) {
                $record['state'] = CircuitState::HalfOpen->value;
                $record['probeInFlight'] = true;
                $this->save($service, $record);

                return true;
            }

            return false;
        }

        if (!$record['probeInFlight']) {
            $record['probeInFlight'] = true;
            $this->save($service, $record);

            return true;
        }

        return false;
    }

    public function guard(string $service): void
    {
        if (!$this->allowRequest($service)) {
            throw new CircuitOpenException($service);
        }
    }

    public function recordSuccess(string $service): void
    {
        if (!$this->hasRecord($service)) {
            return;
        }

        $this->delete($service);
    }

    public function recordFailure(string $service): void
    {
        $now = $this->clock->now();
        $record = $this->load($service);

        $effectiveState = $record['state'];
        if ($effectiveState === CircuitState::Open->value && $record['openedAt'] !== null) {
            if (($now - $record['openedAt']) >= $this->cooldownSeconds) {
                $effectiveState = CircuitState::HalfOpen->value;
            }
        }

        if ($effectiveState === CircuitState::HalfOpen->value || $effectiveState === CircuitState::Open->value) {
            $record['state'] = CircuitState::Open->value;
            $record['openedAt'] = $now;
            $record['probeInFlight'] = false;
            $record['failures'] = [$now];
            $this->save($service, $record);

            return;
        }

        $failures = $record['failures'];
        if ($this->windowSeconds > 0) {
            $failures = array_values(array_filter(
                $failures,
                fn (int $timestamp): bool => ($now - $timestamp) < $this->windowSeconds,
            ));
        }

        $failures[] = $now;
        $record['failures'] = $failures;

        if (count($failures) >= $this->failureThreshold) {
            $record['state'] = CircuitState::Open->value;
            $record['openedAt'] = $now;
            $record['probeInFlight'] = false;
        }

        $this->save($service, $record);
    }

    public function reset(string $service): void
    {
        $this->delete($service);
    }

    /**
     * @return array{state:string,failures:list<int>,openedAt:?int,probeInFlight:bool}
     */
    private function load(string $service): array
    {
        $raw = null;

        if ($this->cache !== null) {
            $item = $this->cache->getItem($this->cacheKey($service));
            if ($item->isHit()) {
                $raw = $item->get();
            }
        } else {
            $raw = $this->records[$service] ?? null;
        }

        if (!is_array($raw)) {
            return $this->defaultRecord();
        }

        $state = is_string($raw['state'] ?? null) && CircuitState::tryFrom($raw['state']) !== null
            ? $raw['state']
            : CircuitState::Closed->value;

        $failures = [];
        if (is_array($raw['failures'] ?? null)) {
            foreach ($raw['failures'] as $ts) {
                if (is_int($ts)) {
                    $failures[] = $ts;
                }
            }
        }

        $openedAt = is_int($raw['openedAt'] ?? null) ? $raw['openedAt'] : null;
        $probeInFlight = (bool) ($raw['probeInFlight'] ?? false);

        return [
            'state' => $state,
            'failures' => $failures,
            'openedAt' => $openedAt,
            'probeInFlight' => $probeInFlight,
        ];
    }

    /**
     * @param array{state:string,failures:list<int>,openedAt:?int,probeInFlight:bool} $record
     */
    private function save(string $service, array $record): void
    {
        if ($this->cache !== null) {
            $item = $this->cache->getItem($this->cacheKey($service));
            $item->set($record);
            $item->expiresAfter(max($this->cooldownSeconds, $this->windowSeconds, 300) * 2);
            $this->cache->save($item);

            return;
        }

        $this->records[$service] = $record;
    }

    private function hasRecord(string $service): bool
    {
        if ($this->cache !== null) {
            return $this->cache->getItem($this->cacheKey($service))->isHit();
        }

        return isset($this->records[$service]);
    }

    private function delete(string $service): void
    {
        if ($this->cache !== null) {
            $this->cache->deleteItem($this->cacheKey($service));

            return;
        }

        unset($this->records[$service]);
    }

    /**
     * @return array{state:string,failures:list<int>,openedAt:?int,probeInFlight:bool}
     */
    private function defaultRecord(): array
    {
        return [
            'state' => CircuitState::Closed->value,
            'failures' => [],
            'openedAt' => null,
            'probeInFlight' => false,
        ];
    }

    private function cacheKey(string $service): string
    {
        // PSR-6 rejeita caracteres reservados como `:` e `/`; o hash protege
        // hosts com porta ou identificadores arbitrários.
        return $this->cachePrefix . hash('sha256', $service);
    }
}
