# NeoFramework Serializer

Pacote opcional de normalização, serialização JSON, `JsonResource`, paginação e geração de schemas OpenAPI 3.1 para o NeoFramework Core.

```bash
composer require neoframework/serializer
```

> **Repositório read-only:** o desenvolvimento e as issues acontecem no monorepo [`DiogoGraciano/NeoFramework`](https://github.com/DiogoGraciano/NeoFramework).

## Normalização com atributos PHP 8.4 e integração com `#[Sensitive]`

`Serializer` e `Normalizer` inspecionam propriedades públicas, getters explicitamente anotados e parâmetros promovidos no construtor — incluindo `NeoFramework\Core\Attributes\Sensitive` do Core:

```php
use DateTimeImmutable;
use NeoFramework\Core\Attributes\Sensitive;
use NeoFramework\Serializer\Attributes\DateFormat;
use NeoFramework\Serializer\Attributes\Groups;
use NeoFramework\Serializer\Attributes\Ignore;
use NeoFramework\Serializer\Attributes\MaxDepth;
use NeoFramework\Serializer\Attributes\SerializedName;
use NeoFramework\Serializer\SerializationContext;
use NeoFramework\Serializer\Serializer;

enum AccountStatus: string
{
    case Active = 'active';
    case Suspended = 'suspended';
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
        #[Groups(['admin'])]
        #[Sensitive]
        public string $apiToken,
        #[Groups(['public', 'admin'])]
        #[DateFormat('Y-m-d')]
        public DateTimeImmutable $birthDate,
        #[Groups(['public'])]
        #[MaxDepth(1)]
        public ?UserDto $manager = null,
        #[Ignore]
        public string $internalHash = '',
    ) {
    }
}

$serializer = new Serializer();
$context = (new SerializationContext())->withGroups(['public']);

$array = $serializer->normalize($user, $context);
$json = $serializer->toJson($user, $context);
$response = $serializer->toResponse($user, status: 200, context: $context);
```

Com `redactSensitive: true` (padrão), propriedades marcadas com `#[Sensitive]` são mascaradas com `'[REDACTED]'`. Para exibir o valor real em contextos autorizados, use `$context->withRedactSensitive(false)`.

## `JsonResource`, `ResourceCollection` e `when()`

```php
use NeoFramework\Serializer\JsonResource;
use NeoFramework\Serializer\SerializationContext;

final class UserResource extends JsonResource
{
    public function toArray(SerializationContext $context): array
    {
        return [
            'id' => $this->resource->id,
            'name' => $this->resource->name,
            'api_token' => $this->when($context->hasGroup('admin'), $this->resource->apiToken),
            'role' => $this->when($this->resource->isAdmin, 'admin', 'member'),
        ];
    }
}

$single = $serializer->normalize(UserResource::make($user), $context);
$list = $serializer->normalize(UserResource::collection($users), $context);
```

## Paginação (`OffsetPage` e `CursorPage`)

Ambos os envelopes produzem a estrutura `{data, meta, links}` e funcionam tanto diretamente com `Serializer` quanto encapsulados via `JsonResource::collection(...)`:

```php
use NeoFramework\Serializer\Pagination\CursorPage;
use NeoFramework\Serializer\Pagination\OffsetPage;

$offsetPage = new OffsetPage(
    items: $users,
    total: 42,
    page: 2,
    perPage: 10,
    basePath: '/api/users',
);

$cursorPage = new CursorPage(
    items: $users,
    nextCursor: 'eyJpZCI6MjB9',
    prevCursor: 'eyJpZCI6MTB9',
    perPage: 10,
    basePath: '/api/users',
);

$paginatedResponse = $serializer->toResponse(UserResource::collection($offsetPage));
```

## Schemas OpenAPI 3.1 (`SerializerOpenApiSchemaBuilder`)

`SerializerOpenApiSchemaBuilder` gera definições OpenAPI 3.1 / JSON Schema 2020-12 respeitando grupos, `#[SerializedName]`, `#[Ignore]`, `#[DateFormat]`, `#[Sensitive]` (`format: 'password'`), `BackedEnum`, tipos anuláveis e classes aninhadas:

```php
use NeoFramework\Serializer\OpenApi\SerializerOpenApiSchemaBuilder;

$builder = new SerializerOpenApiSchemaBuilder();
$schema = $builder->schemaForClass(UserDto::class, ['public']);
$components = $builder->components();
```
