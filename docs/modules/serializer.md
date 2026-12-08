# Serializer e API Resources

O módulo `NeoFramework\Serializer` oferece normalização baseada em atributos PHP 8.4, serialização JSON, recursos estruturados (`JsonResource` e `ResourceCollection`), paginação padronizada (`OffsetPage` e `CursorPage`) e geração de schemas OpenAPI 3.1 para o NeoFramework Core.

## Instalação

```bash
composer require neoframework/serializer
```

## Normalização com atributos e `#[Sensitive]`

`Serializer` e `Normalizer` inspecionam propriedades públicas, parâmetros promovidos no construtor e métodos públicos sem parâmetros obrigatórios anotados com `#[Groups]` ou `#[SerializedName]`, respeitando também `NeoFramework\Core\Attributes\Sensitive` e `NeoFramework\Core\Attributes\ListOf`:

```php
<?php
declare(strict_types=1);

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

### Opções do `SerializationContext`

`SerializationContext` é imutável e controla o comportamento de normalização:

- `withGroups(...)`: filtra membros pelos nomes definidos em `#[Groups]` (vazio por padrão, incluindo todos os membros).
- `withMaxDepth(int $maxDepth)`: limita a profundidade global de recursão (padrão `16`); pode ser restringida por campo via `#[MaxDepth]`.
- `withDateFormat(string $dateFormat)`: define o formato padrão de `DateTimeInterface` (padrão `DateTimeInterface::ATOM`); sobrescrevível por campo com `#[DateFormat]`.
- `withRedactSensitive(bool $redactSensitive = true, ?string $sensitiveReplacement = null)`: controla a redação de campos marcados com `#[Sensitive]` (padrão `true` com `'[REDACTED]'`).
- `withCircularReferencePolicy('null' | 'throw')`: retorna `null` (padrão) ou lança `SerializerException` ao detectar referência cíclica.
- `withSkipNulls(bool $skipNulls = true)`: omite chaves de arrays associativos e propriedades de objetos cujo valor normalizado seja `null`.

## `JsonResource`, `ResourceCollection` e `when()`

Para respostas de API desacopladas do layout interno das entidades, estenda `NeoFramework\Serializer\JsonResource`:

```php
<?php
declare(strict_types=1);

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

Quando o terceiro argumento de `$this->when()` é omitido e a condição é falsa, a chave é suprimida do payload final (via `MissingValue`).

## Paginação (`OffsetPage` e `CursorPage`)

Ambos os envelopes produzem a estrutura `{data, meta, links}` e podem ser usados diretamente com `Serializer` ou combinados com `JsonResource::collection(...)`:

```php
<?php
declare(strict_types=1);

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

- `OffsetPage`: `meta` inclui `total`, `page`, `perPage`, `lastPage` e `hasMore`; `links` inclui `self`, `first`, `prev`, `next` e `last` quando `basePath` é informado.
- `CursorPage`: `meta` inclui `perPage`, `nextCursor`, `prevCursor` e `hasMore`; `links` inclui `prev` e `next` quando `basePath` é informado.

## Schemas OpenAPI 3.1 (`SerializerOpenApiSchemaBuilder`)

`SerializerOpenApiSchemaBuilder` gera definições OpenAPI 3.1 / JSON Schema 2020-12 respeitando `#[Groups]`, `#[SerializedName]`, `#[Ignore]`, `#[DateFormat]`, `#[Sensitive]` (`format: 'password'`), `#[ListOf]`, `BackedEnum`, `UnitEnum`, tipos anuláveis, unions e referências cíclicas:

```php
<?php
declare(strict_types=1);

use NeoFramework\Serializer\OpenApi\SerializerOpenApiSchemaBuilder;

$builder = new SerializerOpenApiSchemaBuilder();
$schema = $builder->schemaForClass(UserDto::class, ['public']);
$pageSchema = $builder->offsetPageSchema(UserDto::class, ['public']);
$cursorSchema = $builder->cursorPageSchema(UserDto::class, ['public']);
$components = $builder->components();
```

Veja também [OpenAPI 3.1](/reference/openapi) e [Respostas e streaming](/reference/responses).
