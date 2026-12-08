<?php

declare(strict_types=1);

namespace NeoFramework\Core\Session;

use NeoFramework\Core\Http\RequestScopeInterface;

/**
 * Estado de sessão vinculado ao `RequestScope` da requisição/corrotina corrente.
 *
 * Mantém todo o ciclo de vida (hidratação lazy, regeneração de ID, destruição e
 * persistência ao fim da requisição) sem tocar em `$_SESSION`, `$_COOKIE` ou
 * `session_start()`.
 *
 * @internal
 */
final class ScopedSessionState
{
    public const SCOPE_KEY = 'neoframework.session_state';

    public ?string $id;
    public readonly ?string $incomingId;
    public bool $started = false;
    public bool $dirty = false;
    public bool $destroyed = false;

    /** @var list<string> */
    public array $idsToDestroy = [];

    public function __construct(
        public readonly SessionStoreInterface $store,
        ?string $incomingId = null,
        public readonly int $ttlSeconds = 7200,
    ) {
        $this->incomingId = ($incomingId !== null && $incomingId !== '') ? $incomingId : null;
        $this->id = $this->incomingId;
    }

    /**
     * Carrega a sessão do store sob demanda (ou cria um novo ID seguro quando `$createIfMissing`).
     * Retorna `null` quando a sessão não precisou ser iniciada.
     *
     * @return array<string,mixed>|null
     */
    public function hydrate(bool $createIfMissing): ?array
    {
        if ($this->started) {
            return null;
        }

        if ($this->id !== null) {
            $loaded = $this->store->read($this->id);
            if ($loaded !== null) {
                $this->started = true;

                return $loaded;
            }
            if (!$createIfMissing) {
                return null;
            }
            // ID recebido não existe ou expirou: gera um ID novo (evita session fixation).
            $this->id = bin2hex(random_bytes(32));
            $this->started = true;
            $this->dirty = true;

            return [];
        }

        if (!$createIfMissing) {
            return null;
        }

        $this->id = bin2hex(random_bytes(32));
        $this->started = true;
        $this->dirty = true;

        return [];
    }

    public function regenerateId(bool $deleteOldSession = true): string
    {
        if ($deleteOldSession && $this->id !== null) {
            $this->idsToDestroy[] = $this->id;
        }
        $this->id = bin2hex(random_bytes(32));
        $this->started = true;
        $this->destroyed = false;
        $this->dirty = true;

        return $this->id;
    }

    public function markDestroyed(): bool
    {
        if ($this->id !== null) {
            $this->idsToDestroy[] = $this->id;
        }
        $wasActive = $this->started || $this->incomingId !== null;
        $this->id = null;
        $this->started = false;
        $this->dirty = false;
        $this->destroyed = true;

        return $wasActive;
    }

    /**
     * Persiste alterações e remove IDs invalidados no store ao fim da requisição.
     *
     * @param array<string,mixed>|null $data
     */
    public function commit(?array $data): void
    {
        foreach ($this->idsToDestroy as $oldId) {
            if ($oldId !== $this->id) {
                $this->store->destroy($oldId);
            }
        }
        $this->idsToDestroy = [];

        if ($this->started && $this->dirty && $this->id !== null) {
            $this->store->write($this->id, $data ?? [], $this->ttlSeconds);
            $this->dirty = false;
        }
    }

    /**
     * Persiste a partir do `RequestScope` antes do `scope->reset()`.
     */
    public function commitFromScope(RequestScopeInterface $scope): void
    {
        $data = $scope->get('neoframework.session', []);
        $this->commit(is_array($data) ? $data : []);
    }
}
