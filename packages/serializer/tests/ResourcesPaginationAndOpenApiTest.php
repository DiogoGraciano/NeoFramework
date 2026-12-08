<?php
declare(strict_types=1);

namespace NeoFramework\Serializer\Tests;

use DateTimeImmutable;
use NeoFramework\Core\Attributes\ListOf;
use NeoFramework\Core\Attributes\Sensitive;
use NeoFramework\Serializer\Attributes\DateFormat;
use NeoFramework\Serializer\Attributes\Groups;
use NeoFramework\Serializer\Attributes\Ignore;
use NeoFramework\Serializer\Attributes\SerializedName;
use NeoFramework\Serializer\JsonResource;
use NeoFramework\Serializer\Normalizer;
use NeoFramework\Serializer\OpenApi\SerializerOpenApiSchemaBuilder;
use NeoFramework\Serializer\Pagination\CursorPage;
use NeoFramework\Serializer\Pagination\OffsetPage;
use NeoFramework\Serializer\ResourceCollection;
use NeoFramework\Serializer\SerializationContext;
use NeoFramework\Serializer\Serializer;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;

enum InvoiceStatus: string
{
    case Draft = 'draft';
    case Paid = 'paid';
}

enum HttpCode: int
{
    case Ok = 200;
    case Created = 201;
}

enum BillingCycle
{
    case Monthly;
    case Yearly;
}

final readonly class ItemLineDto
{
    public function __construct(
        #[Groups(['public', 'admin'])]
        public string $sku,
        #[Groups(['public', 'admin'])]
        public int $quantity,
        #[Groups(['admin'])]
        public float $costPrice,
    ) {
    }
}

final readonly class InvoiceDto
{
    /**
     * @param list<ItemLineDto> $lines
     */
    public function __construct(
        #[Groups(['public', 'admin'])]
        public int $id,
        #[Groups(['public', 'admin'])]
        #[SerializedName('invoice_status')]
        public InvoiceStatus $status,
        #[Groups(['public', 'admin'])]
        #[DateFormat('Y-m-d')]
        public DateTimeImmutable $dueDate,
        #[Groups(['public', 'admin'])]
        public DateTimeImmutable $issuedAt,
        #[Groups(['admin'])]
        #[Sensitive]
        public string $paymentSecret,
        #[Groups(['public', 'admin'])]
        #[ListOf(ItemLineDto::class)]
        public array $lines,
        #[Groups(['public', 'admin'])]
        public ?HttpCode $responseCode = null,
        #[Groups(['public', 'admin'])]
        public ?InvoiceDto $parentInvoice = null,
        #[Ignore]
        public string $internalNote = 'private',
    ) {
    }

    #[Groups(['public'])]
    #[SerializedName('is_paid')]
    public function isPaid(): bool
    {
        return $this->status === InvoiceStatus::Paid;
    }
}

final readonly class SimpleUser
{
    public function __construct(
        public int $id,
        public string $name,
        public bool $isAdmin = false,
        public ?string $secret = null,
    ) {
    }
}

final class SimpleUserResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(SerializationContext $context): array
    {
        /** @var SimpleUser $user */
        $user = $this->resource;

        return [
            'id' => $user->id,
            'name' => $user->name,
            'role' => $this->when($user->isAdmin, 'admin', 'member'),
            'secret' => $this->when($context->hasGroup('admin'), $user->secret),
            'lazy' => $this->when(false, static function (): never {
                throw new RuntimeException('Lazy closure must not be evaluated when false.');
            }),
            'computed' => $this->when(true, static fn (SimpleUser $item): string => strtoupper($item->name)),
            'nullableDefault' => $this->when(false, 'x', null),
        ];
    }
}

final class ResourcesPaginationAndOpenApiTest extends TestCase
{
    public function testJsonResourceMakeWhenAndCollection(): void
    {
        $serializer = new Serializer();
        $alice = new SimpleUser(1, 'Alice', isAdmin: true, secret: 'top-secret');
        $bob = new SimpleUser(2, 'Bob', isAdmin: false, secret: 'bob-secret');

        $publicAlice = $serializer->normalize(SimpleUserResource::make($alice), (new SerializationContext())->withGroups('public'));
        self::assertSame([
            'id' => 1,
            'name' => 'Alice',
            'role' => 'admin',
            'computed' => 'ALICE',
            'nullableDefault' => null,
        ], $publicAlice);
        self::assertArrayNotHasKey('secret', $publicAlice);
        self::assertArrayNotHasKey('lazy', $publicAlice);

        $adminAlice = $serializer->normalize(SimpleUserResource::make($alice), (new SerializationContext())->withGroups('admin'));
        self::assertSame('top-secret', $adminAlice['secret']);

        $collection = SimpleUserResource::collection([$alice, $bob]);
        self::assertInstanceOf(ResourceCollection::class, $collection);
        self::assertCount(2, $collection);

        $normalizedList = $serializer->normalize($collection, (new SerializationContext())->withGroups('public'));
        self::assertCount(2, $normalizedList);
        self::assertSame('member', $normalizedList[1]['role']);
    }

    /**
     * @return iterable<string, array{0: int, 1: int, 2: int, 3: int, 4: bool}>
     */
    public static function offsetMathProvider(): iterable
    {
        yield 'empty total' => [0, 1, 10, 1, false];
        yield 'exact multiple first page' => [20, 1, 10, 2, true];
        yield 'exact multiple last page' => [20, 2, 10, 2, false];
        yield 'partial last page middle' => [25, 2, 10, 3, true];
        yield 'partial last page end' => [25, 3, 10, 3, false];
    }

    #[DataProvider('offsetMathProvider')]
    public function testOffsetPageLastPageAndHasMore(int $total, int $page, int $perPage, int $expectedLastPage, bool $expectedHasMore): void
    {
        $offsetPage = new OffsetPage([], total: $total, page: $page, perPage: $perPage);

        self::assertSame($expectedLastPage, $offsetPage->lastPage());
        self::assertSame($expectedHasMore, $offsetPage->hasMore());
    }

    public function testOffsetPageEnvelopeWithAndWithoutBasePathAndResourceCollection(): void
    {
        $users = [
            new SimpleUser(1, 'Alice', true, 's1'),
            new SimpleUser(2, 'Bob', false, 's2'),
        ];

        $page = new OffsetPage(
            items: $users,
            total: 42,
            page: 2,
            perPage: 10,
            basePath: '/api/users?role=active',
        );

        $serializer = new Serializer();
        $envelope = $serializer->normalize(
            SimpleUserResource::collection($page),
            (new SerializationContext())->withGroups('public'),
        );

        self::assertCount(2, $envelope['data']);
        self::assertSame('ALICE', $envelope['data'][0]['computed']);
        self::assertSame([
            'total' => 42,
            'page' => 2,
            'perPage' => 10,
            'lastPage' => 5,
            'hasMore' => true,
        ], $envelope['meta']);
        self::assertSame([
            'self' => '/api/users?role=active&page=2&perPage=10',
            'first' => '/api/users?role=active&page=1&perPage=10',
            'prev' => '/api/users?role=active&page=1&perPage=10',
            'next' => '/api/users?role=active&page=3&perPage=10',
            'last' => '/api/users?role=active&page=5&perPage=10',
        ], $envelope['links']);

        $noLinks = (new OffsetPage($users, total: 2, page: 1, perPage: 10))->toEnvelope(new Normalizer());
        self::assertSame([
            'self' => null,
            'first' => null,
            'prev' => null,
            'next' => null,
            'last' => null,
        ], $noLinks['links']);
    }

    public function testCursorPageEnvelopeAndResourceCollection(): void
    {
        $users = [new SimpleUser(10, 'Carla', false, 's10')];

        $cursorPage = new CursorPage(
            items: $users,
            nextCursor: 'cursor_20',
            prevCursor: 'cursor_00',
            perPage: 15,
            basePath: '/api/users',
        );

        self::assertTrue($cursorPage->hasMore());

        $serializer = new Serializer();
        $envelope = $serializer->normalize(
            SimpleUserResource::collection($cursorPage),
            (new SerializationContext())->withGroups('admin'),
        );

        self::assertCount(1, $envelope['data']);
        self::assertSame('s10', $envelope['data'][0]['secret']);
        self::assertSame([
            'perPage' => 15,
            'nextCursor' => 'cursor_20',
            'prevCursor' => 'cursor_00',
            'hasMore' => true,
        ], $envelope['meta']);
        self::assertSame([
            'prev' => '/api/users?cursor=cursor_00&perPage=15',
            'next' => '/api/users?cursor=cursor_20&perPage=15',
        ], $envelope['links']);

        $lastCursorPage = new CursorPage($users, nextCursor: null, prevCursor: null);
        self::assertFalse($lastCursorPage->hasMore());
        self::assertSame(['prev' => null, 'next' => null], $lastCursorPage->toEnvelope(new Normalizer())['links']);
    }

    public function testOpenApiSchemaBuilderHonorsGroupsAttributesEnumsNullabilityAndNestedCycles(): void
    {
        $builder = new SerializerOpenApiSchemaBuilder();

        $publicSchema = $builder->schemaForClass(InvoiceDto::class, ['public']);

        self::assertSame('object', $publicSchema['type']);
        self::assertArrayHasKey('id', $publicSchema['properties']);
        self::assertArrayHasKey('invoice_status', $publicSchema['properties']);
        self::assertArrayHasKey('dueDate', $publicSchema['properties']);
        self::assertArrayHasKey('issuedAt', $publicSchema['properties']);
        self::assertArrayHasKey('lines', $publicSchema['properties']);
        self::assertArrayHasKey('responseCode', $publicSchema['properties']);
        self::assertArrayHasKey('parentInvoice', $publicSchema['properties']);
        self::assertArrayHasKey('is_paid', $publicSchema['properties']);

        self::assertArrayNotHasKey('paymentSecret', $publicSchema['properties']);
        self::assertArrayNotHasKey('internalNote', $publicSchema['properties']);

        self::assertSame(['$ref' => '#/components/schemas/InvoiceStatus'], $publicSchema['properties']['invoice_status']);
        self::assertSame(['type' => 'string', 'format' => 'date'], $publicSchema['properties']['dueDate']);
        self::assertSame(['type' => 'string', 'format' => 'date-time'], $publicSchema['properties']['issuedAt']);
        self::assertSame([
            'type' => 'array',
            'items' => ['$ref' => '#/components/schemas/ItemLineDto'],
        ], $publicSchema['properties']['lines']);
        self::assertSame([
            'anyOf' => [
                ['$ref' => '#/components/schemas/HttpCode'],
                ['type' => 'null'],
            ],
        ], $publicSchema['properties']['responseCode']);
        self::assertSame([
            'anyOf' => [
                ['$ref' => '#/components/schemas/InvoiceDto'],
                ['type' => 'null'],
            ],
        ], $publicSchema['properties']['parentInvoice']);
        self::assertSame(['type' => 'boolean'], $publicSchema['properties']['is_paid']);

        self::assertSame(
            ['id', 'invoice_status', 'dueDate', 'issuedAt', 'lines', 'is_paid'],
            $publicSchema['required'],
        );

        $adminSchema = $builder->schemaForClass(InvoiceDto::class, ['admin']);
        self::assertArrayHasKey('paymentSecret', $adminSchema['properties']);
        self::assertSame(['type' => 'string', 'format' => 'password'], $adminSchema['properties']['paymentSecret']);
        self::assertArrayNotHasKey('is_paid', $adminSchema['properties']);

        $components = $builder->components();
        self::assertArrayHasKey('InvoiceDto', $components);
        self::assertArrayHasKey('InvoiceDto_admin', $components);
        self::assertArrayHasKey('InvoiceStatus', $components);
        self::assertArrayHasKey('HttpCode', $components);
        self::assertArrayHasKey('ItemLineDto', $components);

        self::assertSame([
            'type' => 'string',
            'enum' => ['draft', 'paid'],
        ], $components['InvoiceStatus']);

        self::assertSame([
            'type' => 'integer',
            'enum' => [200, 201],
        ], $components['HttpCode']);

        // Nested ItemLineDto under public group excludes costPrice.
        self::assertArrayNotHasKey('costPrice', $components['ItemLineDto']['properties']);
        self::assertArrayHasKey('costPrice', $components['ItemLineDto_admin']['properties']);
    }

    public function testOpenApiPaginationHelpersAndJsonSerializablePages(): void
    {
        $builder = new SerializerOpenApiSchemaBuilder();

        $offsetSchema = $builder->offsetPageSchema(SimpleUser::class);
        $cursorSchema = $builder->cursorPageSchema(SimpleUser::class);

        self::assertSame(['$ref' => '#/components/schemas/SimpleUser'], $offsetSchema['properties']['data']['items']);
        self::assertSame(['$ref' => '#/components/schemas/SimpleUser'], $cursorSchema['properties']['data']['items']);
        self::assertArrayHasKey('SimpleUser', $builder->components());

        $unionAndUnitDto = new class {
            public BillingCycle $cycle = BillingCycle::Monthly;
            public int|string|null $externalId = null;

            #[DateFormat('H:i:s')]
            public DateTimeImmutable $cutoffTime;

            #[DateFormat('d/m/Y')]
            public DateTimeImmutable $brDate;
        };
        $extraSchema = $builder->schemaForClass($unionAndUnitDto::class);
        self::assertSame(['$ref' => '#/components/schemas/BillingCycle'], $extraSchema['properties']['cycle']);
        self::assertSame([
            'anyOf' => [
                ['type' => 'string'],
                ['type' => 'integer'],
                ['type' => 'null'],
            ],
        ], $extraSchema['properties']['externalId']);
        self::assertSame(['type' => 'string', 'format' => 'time'], $extraSchema['properties']['cutoffTime']);
        self::assertSame(['type' => 'string'], $extraSchema['properties']['brDate']);
        self::assertSame([
            'type' => 'string',
            'enum' => ['Monthly', 'Yearly'],
        ], $builder->components()['BillingCycle']);

        $offsetJson = json_encode(new OffsetPage([new SimpleUser(1, 'Ana')], total: 1), JSON_THROW_ON_ERROR);
        $cursorJson = json_encode(new CursorPage([new SimpleUser(1, 'Ana')], nextCursor: 'c2'), JSON_THROW_ON_ERROR);

        self::assertStringContainsString('"total":1', $offsetJson);
        self::assertStringContainsString('"nextCursor":"c2"', $cursorJson);
    }
}
