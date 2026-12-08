# NeoFramework Features

Pacote opcional de feature flags, rollouts graduais e bloqueio de rotas por atributos para o NeoFramework Core.

```bash
composer require neoframework/features
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Gerenciamento de flags (`FeatureManager`)

```php
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Stores\InMemoryFeatureStore;

$features = new FeatureManager(new InMemoryFeatureStore());

$features->define('novo-checkout', static fn (IdentityInterface|string|null $scope): bool => $scope instanceof IdentityInterface);
$features->define('tema', static fn (): string => 'ocean-v2');

if ($features->active('novo-checkout', $user)) {
    // recurso habilitado para a identidade atual
}

$tema = $features->value('tema'); // 'ocean-v2'

// Escopo dedicado
$scoped = $features->for($user);
$scoped->activate('banner-promocional', ['desconto' => 15]);
$scoped->active('banner-promocional'); // true
$scoped->value('banner-promocional');  // ['desconto' => 15]
$scoped->deactivate('banner-promocional');
$scoped->forget('banner-promocional');
```

## Rollout percentual determinístico

`defineRollout()` distribui o recurso de forma consistente (sticky) por escopo usando hash determinístico:

```php
$features->defineRollout('busca-ia', 25); // ~25% dos usuários/escopos

$features->active('busca-ia', $user); // sempre o mesmo resultado para o mesmo escopo
```

## Atributo `#[Feature]` e `FeatureGateMiddleware`

Proteja controllers ou actions específicas e retorne respostas `application/problem+json` (RFC 9457) quando o recurso estiver inativo:

```php
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Middleware;
use NeoFramework\Core\Attributes\Route;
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

## Stores disponíveis

- `InMemoryFeatureStore`: armazenamento em memória para runtime ou testes.
- `CacheFeatureStore`: adapter PSR-6 sobre `Psr\Cache\CacheItemPoolInterface` com índice de chaves para `purge()` e `allForScope()`.
- `PdoFeatureStore`: persistência em PostgreSQL, MySQL/MariaDB ou SQLite na tabela `neo_feature_flags` (criada via `$store->ensureSchema()`).

```php
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Stores\CacheFeatureStore;
use NeoFramework\Features\Stores\PdoFeatureStore;

$cacheFeatures = new FeatureManager(new CacheFeatureStore($cachePool));

$pdoStore = new PdoFeatureStore($pdo);
$pdoStore->ensureSchema();
$dbFeatures = new FeatureManager($pdoStore);
```

## Testes com `FakeFeatures`

```php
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
```
