<?php
declare(strict_types=1);

namespace NeoFramework\Features\Tests;

use InvalidArgumentException;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\SimpleIdentity;
use NeoFramework\Core\Http\RequestScope;
use NeoFramework\Core\Http\RequestScopeContext;
use NeoFramework\Core\Http\ResettableInterface;
use NeoFramework\Features\FeatureManager;
use NeoFramework\Features\Stores\InMemoryFeatureStore;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class FeatureManagerTest extends TestCase
{
    protected function tearDown(): void
    {
        while (($scope = RequestScopeContext::current()) !== null) {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }
    }

    public function testUndefinedFeatureDefaultsToInactiveAndFalse(): void
    {
        $features = new FeatureManager();

        self::assertFalse($features->active('unknown'));
        self::assertTrue($features->inactive('unknown'));
        self::assertFalse($features->value('unknown'));
    }

    public function testResolversSupportBooleanCallableAndRichValues(): void
    {
        $features = new FeatureManager();
        $features
            ->define('static-on', true)
            ->define('static-off', false)
            ->define('vip-only', static fn (IdentityInterface|string|null $scope): bool => $scope instanceof IdentityInterface && $scope->id() === 'vip')
            ->define('theme', static fn (IdentityInterface|string|null $scope): string => $scope === 'mobile' ? 'compact' : 'ocean');

        $vip = new SimpleIdentity('vip');
        $guest = new SimpleIdentity('guest');

        self::assertTrue($features->active('static-on'));
        self::assertFalse($features->active('static-off'));
        self::assertTrue($features->active('vip-only', $vip));
        self::assertFalse($features->active('vip-only', $guest));
        self::assertFalse($features->active('vip-only'));

        self::assertTrue($features->active('theme'));
        self::assertSame('ocean', $features->value('theme'));
        self::assertSame('compact', $features->value('theme', 'mobile'));
    }

    #[DataProvider('rolloutBoundariesProvider')]
    public function testRolloutBoundariesAndStickiness(int $percentage, bool $expected): void
    {
        $features = new FeatureManager();
        $features->defineRollout('gradual', $percentage);

        for ($i = 0; $i < 20; $i++) {
            $user = new SimpleIdentity('user-' . $i);
            self::assertSame($expected, $features->active('gradual', $user));
            self::assertSame($expected, $features->active('gradual', $user));
        }
    }

    /** @return array<string,array{0:int,1:bool}> */
    public static function rolloutBoundariesProvider(): array
    {
        return [
            'zero percent disables all scopes' => [0, false],
            'hundred percent enables all scopes' => [100, true],
        ];
    }

    public function testFiftyPercentRolloutIsStickyAndBalanced(): void
    {
        $features = new FeatureManager();
        $features->defineRollout('search-v2', 50);

        $enabledCount = 0;
        $firstPass = [];

        for ($i = 0; $i < 200; $i++) {
            $user = new SimpleIdentity('user-' . $i);
            $state = $features->active('search-v2', $user);
            $firstPass[$i] = $state;
            if ($state) {
                $enabledCount++;
            }
        }

        self::assertGreaterThan(65, $enabledCount);
        self::assertLessThan(135, $enabledCount);

        $features->reset();
        for ($i = 0; $i < 200; $i++) {
            $user = new SimpleIdentity('user-' . $i);
            self::assertSame($firstPass[$i], $features->active('search-v2', $user));
        }
    }

    #[DataProvider('invalidRolloutProvider')]
    public function testRolloutRejectsOutOfRangePercentages(int $percentage): void
    {
        $features = new FeatureManager();

        $this->expectException(InvalidArgumentException::class);
        $features->defineRollout('invalid', $percentage);
    }

    /** @return array<string,array{0:int}> */
    public static function invalidRolloutProvider(): array
    {
        return [
            'negative' => [-1],
            'over hundred' => [101],
        ];
    }

    public function testActivateDeactivateForgetPurgeAndAll(): void
    {
        $features = new FeatureManager(new InMemoryFeatureStore());
        $features->define('beta', static fn (): bool => false);
        $features->define('pricing', static fn (): array => ['plan' => 'standard']);

        $userA = new SimpleIdentity('a');
        $userB = new SimpleIdentity('b');

        $features->activate('beta', $userA);
        $features->activate('pricing', $userA, ['plan' => 'enterprise']);
        $features->activate('global-banner', value: 'welcome');

        self::assertTrue($features->active('beta', $userA));
        self::assertFalse($features->active('beta', $userB));
        self::assertSame(['plan' => 'enterprise'], $features->value('pricing', $userA));
        self::assertSame(['plan' => 'standard'], $features->value('pricing', $userB));
        self::assertSame('welcome', $features->value('global-banner', $userB));

        $features->deactivate('global-banner', $userB);
        self::assertFalse($features->active('global-banner', $userB));
        self::assertTrue($features->active('global-banner', $userA));

        self::assertSame([
            'beta' => true,
            'global-banner' => 'welcome',
            'pricing' => ['plan' => 'enterprise'],
        ], $features->all($userA));

        $features->forget('beta', $userA);
        self::assertFalse($features->active('beta', $userA));

        $features->purge('pricing');
        self::assertSame(['plan' => 'standard'], $features->value('pricing', $userA));

        $features->purge();
        self::assertFalse($features->active('global-banner'));
    }

    public function testScopedFeatureManagerDelegatesAllOperations(): void
    {
        $features = new FeatureManager();
        $scoped = $features->for('tenant:acme');

        $scoped->activate('webhooks', ['retries' => 5]);
        self::assertTrue($scoped->active('webhooks'));
        self::assertFalse($scoped->inactive('webhooks'));
        self::assertSame(['retries' => 5], $scoped->value('webhooks'));
        self::assertSame(['webhooks' => ['retries' => 5]], $scoped->all());

        $scoped->deactivate('webhooks');
        self::assertFalse($scoped->active('webhooks'));
        self::assertTrue($scoped->inactive('webhooks'));

        $scoped->forget('webhooks');
        self::assertSame([], $scoped->all());
    }

    public function testScopeKeyNormalization(): void
    {
        self::assertSame('__global__', FeatureManager::normalizeScope(null));
        self::assertSame('identity:42', FeatureManager::normalizeScope(new SimpleIdentity('42')));
        self::assertSame('tenant:blue', FeatureManager::normalizeScope('tenant:blue'));
    }

    public function testRequestScopeMemoizationIsolationAndReset(): void
    {
        $calls = 0;
        $features = new FeatureManager();
        $features->define('expensive', static function () use (&$calls): string {
            $calls++;

            return 'v' . $calls;
        });

        self::assertInstanceOf(ResettableInterface::class, $features);

        $other = new FeatureManager();
        $other->define('expensive', static fn (): string => 'other');

        $scope1 = new RequestScope();
        RequestScopeContext::enter($scope1);
        try {
            self::assertSame('v1', $features->value('expensive'));
            self::assertSame('v1', $features->value('expensive'));
            self::assertTrue($features->active('expensive'));
            self::assertSame('other', $other->value('expensive'));
            self::assertSame(1, $calls);

            $features->activate('expensive', value: 'override');
            self::assertSame('override', $features->value('expensive'));

            $features->forget('expensive');
            self::assertSame('v2', $features->value('expensive'));
            self::assertSame(2, $calls);
        } finally {
            $scope1->reset();
            RequestScopeContext::leave($scope1);
        }

        $scope2 = new RequestScope();
        RequestScopeContext::enter($scope2);
        try {
            self::assertSame('v3', $features->value('expensive'));
            self::assertSame(3, $calls);
        } finally {
            $scope2->reset();
            RequestScopeContext::leave($scope2);
        }

        // Outside RequestScopeContext, local memo caches until reset().
        self::assertSame('v4', $features->value('expensive'));
        self::assertSame('v4', $features->value('expensive'));
        self::assertSame(4, $calls);

        $features->reset();
        self::assertSame('v5', $features->value('expensive'));
        self::assertSame(5, $calls);
    }

    public function testGlobalMutationInvalidatesPerScopeMemoInSameRequest(): void
    {
        $features = new FeatureManager();
        $user = new SimpleIdentity('u1');

        $scope = new RequestScope();
        RequestScopeContext::enter($scope);
        try {
            self::assertFalse($features->active('new-ui', $user));
            $features->activate('new-ui');
            self::assertTrue($features->active('new-ui', $user));
            $features->deactivate('new-ui');
            self::assertFalse($features->active('new-ui', $user));
        } finally {
            $scope->reset();
            RequestScopeContext::leave($scope);
        }
    }
}
