# Feature Flags

O módulo `NeoFramework\Features` implementa feature flags declarativas, rollouts percentuais determinísticos, persistência em cache ou banco relacional, bloqueio de rotas via atributo `#[Feature]` e `FakeFeatures` para testes.

## Instalação

```bash
composer require neoframework/features
```

Sugestão opcional: `ext-pdo` é necessária apenas se você utilizar `PdoFeatureStore`.

## Gerenciamento de flags (`FeatureManager`)

`FeatureManager` avalia flags considerando overrides por escopo no store, override global (`__global__`) e resolvers registrados via `define()` ou `defineRollout()`:

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Stores\InMemoryFeatureStore;

$features = new FeatureManager(new InMemoryFeatureStore());

// Resolvers dinâmicos ou valores booleanos
$features->define(
    'novo-checkout',
    static fn (IdentityInterface|string|null $scope): bool => $scope instanceof IdentityInterface,
);
$features->define('tema', static fn (): string => 'ocean-v2');

if ($features->active('novo-checkout', $user)) {
    // recurso ativo para o usuário
}

$tema = $features->value('tema'); // 'ocean-v2'

// API fluente vinculada a um escopo específico (ScopedFeatureManager)
$scoped = $features->for($user);
$scoped->activate('banner-promocional', ['desconto' => 15]);
$scoped->active('banner-promocional'); // true
$scoped->value('banner-promocional');  // ['desconto' => 15]
$scoped->deactivate('banner-promocional');
$scoped->forget('banner-promocional'); // remove o override e volta para o resolver/global
```

`FeatureManager::normalizeScope()` aceita `null` (`'__global__'`), `IdentityInterface` (`'identity:' . $scope->id()`) ou qualquer `string` (como `'tenant:acme'`). Também estão disponíveis `inactive()`, `all()`, `purge(?string $feature = null)` e `reset()`.

## Rollout percentual determinístico

`defineRollout()` calcula um bucket `0..99` com hash SHA-256 de `"{$name}:{$scopeKey}"`, garantindo que o mesmo escopo receba sempre o mesmo resultado (sticky rollout):

```php
$features->defineRollout('busca-ia', percentage: 25);

$ativoParaUsuario = $features->active('busca-ia', $user);
```

## Isolamento em runtimes persistentes

`FeatureManager` implementa `ResettableInterface` e mantém memoização por requisição. Quando existe um `RequestScope` ativo em `RequestScopeContext::current()`, as avaliações memoizadas ficam isoladas em um `WeakMap` dentro do `RequestScope` da requisição ou coroutine atual — evitando vazamento de flags entre requisições em FrankenPHP, RoadRunner, Swoole e Workerman.

## Bloqueio de rotas com `#[Feature]` e `FeatureGateMiddleware`

Use o atributo repetível `#[Feature]` em classes de controller ou métodos de action em conjunto com `FeatureGateMiddleware` (PSR-15). O middleware identifica automaticamente o usuário autenticado via `AuthContext::current()->identity` (ou `RequestAttributes::AUTH_IDENTITY`):

```php
<?php
declare(strict_types=1);

use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\{Middleware, Route};
use NeoFramework\Core\Response;
use NeoFramework\Features\Attributes\Feature;
use NeoFramework\Features\Middleware\FeatureGateMiddleware;

#[Middleware(FeatureGateMiddleware::class)]
#[Feature('painel-beta', statusWhenDisabled: 404, message: 'Recurso indisponível')]
final class BetaController extends Controller
{
    #[Route('/beta/relatorios', ['GET'])]
    #[Feature('relatorios-v2', statusWhenDisabled: 403, message: 'Relatórios desabilitados')]
    public function relatorios(): Response
    {
        return $this->json(['ok' => true]);
    }
}
```

Quando alguma flag declarada na classe ou no método estiver inativa, `FeatureGateMiddleware` responde imediatamente em formato RFC 9457 (`application/problem+json`) com o `statusWhenDisabled` e a `message` configurados.

## Stores disponíveis (`FeatureStoreInterface`)

- **`InMemoryFeatureStore`:** armazenamento efêmero em memória para processo único ou testes.
- **`CacheFeatureStore`:** adapter PSR-6 sobre `Psr\Cache\CacheItemPoolInterface` (`prefix` e `ttl` configuráveis) que mantém um índice próprio de chaves para que `purge()` e `allForScope()` não limpem entradas não relacionadas do pool de cache.
- **`PdoFeatureStore`:** persistência relacional compatível com PostgreSQL, MySQL/MariaDB e SQLite na tabela `neo_feature_flags` (criada com `$store->ensureSchema()` ou `PdoFeatureStore::schemaStatements($driver, $table)`).

```php
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Stores\{CacheFeatureStore, PdoFeatureStore};

$cacheFeatures = new FeatureManager(
    new CacheFeatureStore($cachePool, prefix: 'neoframework_features_', ttl: 3600)
);

$pdoStore = new PdoFeatureStore($pdo, table: 'neo_feature_flags');
$pdoStore->ensureSchema();
$dbFeatures = new FeatureManager($pdoStore);
```

## Testes com `FakeFeatures`

`FakeFeatures` estende `FeatureManager` sobre `InMemoryFeatureStore`, registrando cada consulta feita por `active()`, `inactive()` e `value()` para asserções em testes:

```php
<?php
declare(strict_types=1);

use NeoFramework\Features\Testing\FakeFeatures;

$fake = new FakeFeatures();
$fake->activate('novo-checkout');
$fake->set('tema', 'dark', $user);
$fake->deactivate('legado');

$fake->active('novo-checkout');

$fake->assertActive('novo-checkout');
$fake->assertInactive('legado');
$fake->assertChecked('novo-checkout');
$fake->assertNotChecked('nao-usada');
$fake->clearChecks();
```

Veja também [Runtimes persistentes](/operations/runtimes) e [Autenticação e autorização](/reference/auth).
