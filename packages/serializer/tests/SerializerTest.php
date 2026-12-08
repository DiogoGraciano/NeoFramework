<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Tests;

use ArrayIterator;
use DateTimeImmutable;
use DateTimeZone;
use Generator;
use JsonSerializable;
use NeoFramework\Core\Attributes\Sensitive;
use NeoFramework\Core\Response;
use NeoFramework\Serializer\Attributes\DateFormat;
use NeoFramework\Serializer\Attributes\Groups;
use NeoFramework\Serializer\Attributes\Ignore;
use NeoFramework\Serializer\Attributes\MaxDepth;
use NeoFramework\Serializer\Attributes\SerializedName;
use NeoFramework\Serializer\Exceptions\SerializerException;
use NeoFramework\Serializer\SerializationContext;
use NeoFramework\Serializer\Serializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;

enum AccountStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
}

enum PriorityCode: int
{
    case Low = 1;
    case High = 10;
}

enum ColorUnit
{
    case Red;
    case Blue;
}

final readonly class AddressDto
{
    public function __construct(
        #[Groups(['public', 'admin'])]
        public string $city,
        #[Groups(['admin'])]
        public string $zipCode,
    ) {
    }
}

final readonly class UserDto
{
    public function __construct(
        #[Groups(['public', 'admin'])]
        public int $id,
        #[Groups(['public', 'admin'])]
        #[SerializedName('full_name')]
        public string $name,
        #[Groups(['public', 'admin'])]
        public AccountStatus $status,
        #[Groups(['public', 'admin'])]
        #[DateFormat('Y-m-d')]
        public DateTimeImmutable $birthDate,
        #[Groups(['public', 'admin'])]
        public DateTimeImmutable $createdAt,
        #[Groups(['admin'])]
        #[Sensitive]
        public string $apiToken,
        #[Groups(['admin'])]
        #[Sensitive]
        public ?string $recoveryKey = null,
        #[Groups(['public', 'admin'])]
        public ?AddressDto $address = null,
        #[Ignore]
        public string $internalSecret = 'hidden',
        #[Groups(['public'])]
        public ?string $bio = null,
    ) {
    }

    #[Groups(['public'])]
    #[SerializedName('display_name')]
    public function getDisplayName(): string
    {
        return strtoupper($this->name);
    }

    #[Groups(['admin'])]
    public function getTokenHint(): string
    {
        return substr($this->apiToken, 0, 3) . '...';
    }

    public function untaggedHelper(): string
    {
        return 'must-not-appear';
    }
}

final class TreeNode
{
    public function __construct(
        public string $label,
        #[MaxDepth(1)]
        public ?TreeNode $next = null,
    ) {
    }
}

final class CircularNode
{
    public ?CircularNode $peer = null;

    public function __construct(public string $name)
    {
    }
}

final readonly class MoneyValue implements JsonSerializable
{
    public function __construct(
        public int $amount,
        public string $currency,
    ) {
    }

    /** @return array{amount: int, currency: string} */
    public function jsonSerialize(): array
    {
        return [
            'amount' => $this->amount,
            'currency' => $this->currency,
        ];
    }
}

class BaseCredentialDto
{
    public function __construct(
        #[Sensitive]
        public string $secret,
    ) {
    }
}

final class ChildCredentialDto extends BaseCredentialDto
{
    public function __construct(
        string $secret,
        public string $label,
    ) {
        parent::__construct($secret);
    }
}

final class SerializerTest extends TestCase
{
    /**
     * @return iterable<string, array{0: mixed, 1: mixed}>
     */
    public static function scalarAndEnumProvider(): iterable
    {
        yield 'null' => [null, null];
        yield 'bool true' => [true, true];
        yield 'int' => [42, 42];
        yield 'float' => [3.5, 3.5];
        yield 'string' => ['olá', 'olá'];
        yield 'string backed enum' => [AccountStatus::Active, 'active'];
        yield 'int backed enum' => [PriorityCode::High, 10];
        yield 'unit enum' => [ColorUnit::Blue, 'Blue'];
        yield 'datetime atom' => [
            new DateTimeImmutable('2026-05-01T12:30:00+00:00'),
            '2026-05-01T12:30:00+00:00',
        ];
    }

    #[DataProvider('scalarAndEnumProvider')]
    public function testNormalizesScalarsEnumsAndDates(mixed $input, mixed $expected): void
    {
        $serializer = new Serializer();

        self::assertSame($expected, $serializer->normalize($input));
    }

    public function testGroupsFilteringRenamedKeysIgnoredFieldsGettersAndSensitiveRedaction(): void
    {
        $user = $this->sampleUser();
        $serializer = new Serializer();

        $publicNormalized = $serializer->normalize($user, (new SerializationContext())->withGroups('public'));

        self::assertSame([
            'id' => 7,
            'full_name' => 'Ana Silva',
            'status' => 'active',
            'birthDate' => '1995-03-14',
            'createdAt' => '2026-01-10T08:00:00+00:00',
            'address' => [
                'city' => 'São Paulo',
            ],
            'bio' => null,
            'display_name' => 'ANA SILVA',
        ], $publicNormalized);

        $adminRedacted = $serializer->normalize($user, (new SerializationContext())->withGroups(['admin']));

        self::assertSame([
            'id' => 7,
            'full_name' => 'Ana Silva',
            'status' => 'active',
            'birthDate' => '1995-03-14',
            'createdAt' => '2026-01-10T08:00:00+00:00',
            'apiToken' => '[REDACTED]',
            'recoveryKey' => null,
            'address' => [
                'city' => 'São Paulo',
                'zipCode' => '01310-100',
            ],
            'tokenHint' => 'sec...',
        ], $adminRedacted);

        $adminRevealed = $serializer->normalize(
            $user,
            (new SerializationContext())
                ->withGroups(['admin'])
                ->withRedactSensitive(false)
                ->withSkipNulls(true),
        );

        self::assertSame('secret-token-999', $adminRevealed['apiToken']);
        self::assertArrayNotHasKey('recoveryKey', $adminRevealed);
        self::assertArrayNotHasKey('bio', $adminRevealed);
        self::assertArrayNotHasKey('internalSecret', $adminRevealed);
        self::assertArrayNotHasKey('untaggedHelper', $adminRevealed);

        $withStatic = new class {
            public static string $staticIgnored = 'never-serialized';
            public string $uninitialized;
            public string $visible = 'ok';
        };
        self::assertSame(['visible' => 'ok'], $serializer->normalize($withStatic));
    }

    public function testCustomSensitiveReplacementAndCustomDateFormat(): void
    {
        $user = $this->sampleUser();
        $serializer = new Serializer();
        $context = (new SerializationContext())
            ->withGroups(['admin'])
            ->withSensitiveReplacement('***')
            ->withDateFormat('d/m/Y');

        $result = $serializer->normalize($user, $context);

        self::assertSame('***', $result['apiToken']);
        // Property-level #[DateFormat('Y-m-d')] overrides context dateFormat.
        self::assertSame('1995-03-14', $result['birthDate']);
        self::assertSame('10/01/2026', $result['createdAt']);
    }

    public function testMaxDepthAttributeAndContextLimit(): void
    {
        $root = new TreeNode('lvl0', new TreeNode('lvl1', new TreeNode('lvl2', new TreeNode('lvl3'))));
        $serializer = new Serializer();

        $normalized = $serializer->normalize($root);

        self::assertSame([
            'label' => 'lvl0',
            'next' => [
                'label' => 'lvl1',
                'next' => null,
            ],
        ], $normalized);

        $zeroDepth = $serializer->normalize($root, (new SerializationContext())->withMaxDepth(0));
        self::assertSame([
            'label' => 'lvl0',
            'next' => null,
        ], $zeroDepth);
    }

    public function testCircularReferenceNullAndThrowPoliciesAllowDiamondDag(): void
    {
        $a = new CircularNode('A');
        $b = new CircularNode('B');
        $a->peer = $b;
        $b->peer = $a;

        $serializer = new Serializer();

        $nullPolicyResult = $serializer->normalize($a);
        self::assertSame([
            'peer' => [
                'peer' => null,
                'name' => 'B',
            ],
            'name' => 'A',
        ], $nullPolicyResult);

        // Shared non-cyclic object (DAG) must normalize in both branches.
        $shared = new AddressDto('Curitiba', '80000-000');
        $dagResult = $serializer->normalize(['primary' => $shared, 'secondary' => $shared]);
        self::assertSame([
            'primary' => ['city' => 'Curitiba', 'zipCode' => '80000-000'],
            'secondary' => ['city' => 'Curitiba', 'zipCode' => '80000-000'],
        ], $dagResult);

        $this->expectException(SerializerException::class);
        $serializer->normalize($a, (new SerializationContext())->withCircularReferencePolicy('throw'));
    }

    public function testNormalizesStdClassTraversablesAndJsonSerializable(): void
    {
        $serializer = new Serializer();

        $std = new stdClass();
        $std->title = 'Neo';
        $std->status = PriorityCode::Low;

        $generator = (static function (): Generator {
            yield 'first' => new MoneyValue(1500, 'BRL');
            yield 'second' => AccountStatus::Suspended;
        })();

        $iterator = new ArrayIterator(['one', null, 'two']);

        $result = $serializer->normalize([
            'std' => $std,
            'gen' => $generator,
            'list' => $iterator,
        ], (new SerializationContext())->withSkipNulls(true));

        self::assertSame([
            'std' => ['title' => 'Neo', 'status' => 1],
            'gen' => [
                'first' => ['amount' => 1500, 'currency' => 'BRL'],
                'second' => 'suspended',
            ],
            'list' => ['one', null, 'two'],
        ], $result);
    }

    public function testToJsonAndToResponseProduceValidUtf8JsonResponse(): void
    {
        $user = $this->sampleUser();
        $serializer = new Serializer();
        $context = (new SerializationContext())->withGroups(['public']);

        $json = $serializer->toJson($user, $context);
        self::assertStringContainsString('São Paulo', $json);
        self::assertStringNotContainsString('\\u00e3', $json);

        $response = $serializer->toResponse($user, status: 201, context: $context);
        self::assertInstanceOf(Response::class, $response);
        self::assertSame(201, $response->getStatusCode());
        self::assertSame('application/json; charset=UTF-8', $response->getHeaderLine('Content-Type'));
        self::assertSame($json, $response->getContent());
    }

    public function testToJsonThrowsSerializerExceptionOnInvalidFloat(): void
    {
        $serializer = new Serializer();

        $this->expectException(SerializerException::class);
        $serializer->toJson(['invalid' => NAN]);
    }

    public function testInheritedPromotedSensitiveParameterIsRedacted(): void
    {
        $serializer = new Serializer();
        $dto = new ChildCredentialDto('top-secret', 'prod');

        self::assertSame([
            'label' => 'prod',
            'secret' => '[REDACTED]',
        ], $serializer->normalize($dto));
    }

    private function sampleUser(): UserDto
    {
        $tz = new DateTimeZone('UTC');

        return new UserDto(
            id: 7,
            name: 'Ana Silva',
            status: AccountStatus::Active,
            birthDate: new DateTimeImmutable('1995-03-14 00:00:00', $tz),
            createdAt: new DateTimeImmutable('2026-01-10 08:00:00', $tz),
            apiToken: 'secret-token-999',
            recoveryKey: null,
            address: new AddressDto('São Paulo', '01310-100'),
            internalSecret: 'should-not-leak',
            bio: null,
        );
    }
}
