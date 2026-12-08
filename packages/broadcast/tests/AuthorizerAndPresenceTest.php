<?php
declare(strict_types=1);

namespace NeoFramework\Broadcast\Tests;

use NeoFramework\Broadcast\BroadcastException;
use NeoFramework\Broadcast\Channel;
use NeoFramework\Broadcast\ChannelAuthorizer;
use NeoFramework\Broadcast\ChannelType;
use NeoFramework\Broadcast\PresenceMember;
use NeoFramework\Broadcast\PresenceRegistry;
use NeoFramework\Broadcast\Stores\InMemoryPresenceStore;
use NeoFramework\Broadcast\Stores\RedisPresenceStore;
use NeoFramework\Core\Auth\IdentityInterface;
use NeoFramework\Core\Auth\PolicyRegistry;
use NeoFramework\Core\Testing\FakeClock;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Redis as PhpRedis;

final class AuthorizerAndPresenceTest extends TestCase
{
    #[DataProvider('channelAuthorizationPatternProvider')]
    public function testChannelAuthorizerExtractsParametersAcrossPrefixes(
        string $pattern,
        string $channelName,
        bool $shouldMatch,
        array $expectedParams,
    ): void {
        $capturedParams = null;
        $authorizer = (new ChannelAuthorizer())->channel(
            $pattern,
            static function (IdentityInterface $identity, array $params) use (&$capturedParams): bool {
                $capturedParams = $params;

                return $identity->id() === 'user-1';
            },
        );

        $result = $authorizer->check($channelName, $this->identity('user-1'));

        self::assertSame($shouldMatch, $result->authorized);
        self::assertSame($expectedParams, $result->params);
        if ($shouldMatch) {
            self::assertSame($expectedParams, $capturedParams);
        } else {
            self::assertNull($capturedParams);
        }
    }

    /**
     * @return iterable<string, array{0:string,1:string,2:bool,3:array<string,string>}>
     */
    public static function channelAuthorizationPatternProvider(): iterable
    {
        yield 'unprefixed pattern matches plain channel' => ['orders.{orderId}', 'orders.42', true, ['orderId' => '42']];
        yield 'unprefixed pattern matches private channel' => ['orders.{orderId}', 'private-orders.42', true, ['orderId' => '42']];
        yield 'unprefixed pattern matches presence channel' => ['chat.{room}', 'presence-chat.general', true, ['room' => 'general']];
        yield 'explicit private pattern matches private channel' => ['private-orders.{orderId}', 'private-orders.99', true, ['orderId' => '99']];
        yield 'explicit private pattern rejects plain channel' => ['private-orders.{orderId}', 'orders.99', false, []];
        yield 'multi parameter extraction' => ['tenants.{tenantId}.orders.{orderId}', 'private-tenants.acme.orders.77', true, ['tenantId' => 'acme', 'orderId' => '77']];
        yield 'rejects extra dot segment' => ['orders.{orderId}', 'private-orders.42.items', false, []];
    }

    public function testChannelAuthorizerSupportsPresenceArrayPayloadsAndDeniesGuests(): void
    {
        $authorizer = (new ChannelAuthorizer())->channel(
            'presence-chat.{room}',
            static function (IdentityInterface $identity, array $params): bool|array {
                if ($params['room'] === 'vip' && $identity->id() !== 'vip-1') {
                    return false;
                }

                return ['name' => 'Member ' . $identity->id(), 'room' => $params['room']];
            },
        );

        $allowed = $authorizer->authorize('presence-chat.lobby', $this->identity('user-7'));
        self::assertTrue($allowed->authorized);
        self::assertSame(ChannelType::Presence, $allowed->channel->type);
        self::assertSame(['room' => 'lobby'], $allowed->params);
        self::assertSame(['name' => 'Member user-7', 'room' => 'lobby'], $allowed->memberInfo);

        $guest = $authorizer->check('presence-chat.lobby', null);
        self::assertFalse($guest->authorized);
        self::assertFalse($authorizer->allows('presence-chat.vip', $this->identity('user-7')));

        $this->expectException(BroadcastException::class);
        $authorizer->authorize('presence-chat.vip', $this->identity('user-7'));
    }

    public function testChannelAuthorizerIntegratesWithPolicyRegistry(): void
    {
        $policies = new PolicyRegistry();
        $policies->register(
            'orders.view',
            static fn (IdentityInterface $identity, mixed $subject): bool => is_array($subject)
                && ($subject['ownerId'] ?? null) === $identity->id(),
        );
        $policies->register(
            'chat.join',
            static fn (IdentityInterface $identity, mixed $subject): bool => is_array($subject)
                && ($subject['room'] ?? null) === 'devs',
        );

        $authorizer = (new ChannelAuthorizer())
            ->authorizeWithPolicy(
                pattern: 'orders.{orderId}',
                ability: 'orders.view',
                policies: $policies,
                subjectResolver: static fn (array $params, Channel $channel): array => [
                    'orderId' => $params['orderId'],
                    'ownerId' => $params['orderId'] === '42' ? 'user-1' : 'user-2',
                    'channel' => $channel->name,
                ],
            )
            ->authorizeWithPolicy(
                pattern: 'presence-chat.{room}',
                ability: 'chat.join',
                policies: $policies,
                presenceInfoResolver: static fn (IdentityInterface $identity, array $params): array => [
                    'handle' => '@' . $identity->id(),
                    'room' => $params['room'],
                ],
            );

        $orderResult = $authorizer->authorize('private-orders.42', $this->identity('user-1'));
        self::assertTrue($orderResult->authorized);
        self::assertSame(['orderId' => '42'], $orderResult->params);
        self::assertFalse($authorizer->allows('private-orders.42', $this->identity('user-99')));
        self::assertFalse($authorizer->allows('private-orders.99', $this->identity('user-1')));

        $chatResult = $authorizer->authorize('presence-chat.devs', $this->identity('alice'));
        self::assertTrue($chatResult->authorized);
        self::assertSame(['handle' => '@alice', 'room' => 'devs'], $chatResult->memberInfo);
        self::assertFalse($authorizer->allows('presence-chat.random', $this->identity('alice')));
    }

    public function testPresenceRegistryJoinLeaveMembersCountAndTtlExpiration(): void
    {
        $clock = new FakeClock(1_700_000_000);
        $store = new InMemoryPresenceStore($clock);
        $registry = new PresenceRegistry($store, $clock, ttlSeconds: 60);

        $alice = $this->identity('user-alice');
        $bob = $this->identity('user-bob');

        $joinedAlice = $registry->join('presence-chat.lobby', $alice, ['name' => 'Alice']);
        self::assertInstanceOf(PresenceMember::class, $joinedAlice);
        self::assertSame('user-alice', $joinedAlice->id);
        self::assertSame(['name' => 'Alice'], $joinedAlice->info);
        self::assertSame(1_700_000_000, $joinedAlice->joinedAt);

        $registry->join('presence-chat.lobby', $bob, ['name' => 'Bob'], ttlSeconds: 120);
        self::assertSame(2, $registry->count('presence-chat.lobby'));
        self::assertCount(2, $registry->members('presence-chat.lobby'));

        // Atualiza dados de Alice e renova joinedAt.
        $clock->advance(30);
        $registry->join('presence-chat.lobby', $alice, ['name' => 'Alice', 'status' => 'typing'], ttlSeconds: 60);
        self::assertSame(2, $registry->count('presence-chat.lobby'));

        // Em +35s (t = 65), Alice tem TTL restante (até 90), Bob tem TTL restante (até 120).
        $clock->advance(35);
        self::assertSame(2, $registry->count('presence-chat.lobby'));

        // Em +30s (t = 95), Alice expira (30 + 60 = 90 <= 95) e Bob permanece (0 + 120 = 120 > 95).
        $clock->advance(30);
        $remaining = $registry->members('presence-chat.lobby');
        self::assertCount(1, $remaining);
        self::assertSame('user-bob', $remaining[0]->id);
        self::assertSame(1, $registry->count('presence-chat.lobby'));

        $registry->leave('presence-chat.lobby', 'user-bob');
        self::assertSame(0, $registry->count('presence-chat.lobby'));
        self::assertSame([], $registry->members('presence-chat.lobby'));
    }

    public function testRedisPresenceStoreStoresAndPrunesMembersWithTtl(): void
    {
        $clock = new FakeClock(1_000);
        $redisStub = new class ($clock) extends PhpRedis {
            /** @var array<string, array<string, string>> */
            public array $hashes = [];
            /** @var array<string, int> */
            public array $keyExpirations = [];

            public function __construct(private readonly FakeClock $clock)
            {
            }

            public function hSet(string $key, mixed ...$fields_and_vals): int
            {
                $field = (string) ($fields_and_vals[0] ?? '');
                $value = (string) ($fields_and_vals[1] ?? '');
                $isNew = !isset($this->hashes[$key][$field]);
                $this->hashes[$key][$field] = $value;

                return $isNew ? 1 : 0;
            }

            public function expire(string $key, int $timeout, ?string $mode = null): bool
            {
                $this->keyExpirations[$key] = $this->clock->now() + $timeout;

                return true;
            }

            /** @return array<string, string> */
            public function hGetAll(string $key): array
            {
                if (isset($this->keyExpirations[$key]) && $this->keyExpirations[$key] <= $this->clock->now()) {
                    unset($this->hashes[$key], $this->keyExpirations[$key]);
                }

                return $this->hashes[$key] ?? [];
            }

            public function hDel(string $key, string $field, string ...$other_fields): int
            {
                $removed = 0;
                foreach ([$field, ...$other_fields] as $item) {
                    if (isset($this->hashes[$key][$item])) {
                        unset($this->hashes[$key][$item]);
                        $removed++;
                    }
                }

                return $removed;
            }

            public function getLastError(): ?string
            {
                return null;
            }
        };

        $store = new RedisPresenceStore($redisStub, prefix: 'presence:', clock: $clock);
        $registry = new PresenceRegistry($store, $clock, ttlSeconds: 30);

        $registry->join('presence-room.1', $this->identity('u1'), ['name' => 'Ana'], ttlSeconds: 20);
        $registry->join('presence-room.1', $this->identity('u2'), ['name' => 'Beto'], ttlSeconds: 60);

        self::assertArrayHasKey('presence:presence-room.1', $redisStub->hashes);
        self::assertSame(2, $registry->count('presence-room.1'));

        $clock->advance(25);
        $members = $registry->members('presence-room.1');
        self::assertCount(1, $members);
        self::assertSame('u2', $members[0]->id);
        self::assertArrayNotHasKey('u1', $redisStub->hashes['presence:presence-room.1']);

        $registry->leave('presence-room.1', 'u2');
        self::assertSame(0, $registry->count('presence-room.1'));
    }

    private function identity(string $id): IdentityInterface
    {
        return new readonly class ($id) implements IdentityInterface {
            public function __construct(private string $id)
            {
            }

            public function id(): string
            {
                return $this->id;
            }
        };
    }
}
