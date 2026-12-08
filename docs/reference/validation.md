# Validação e DTOs

As regras de validação são declaradas por atributos nos parâmetros do DTO. A biblioteca que avalia a regra fica atrás de `ValidatorInterface` e não vaza para a assinatura do código da aplicação.

## DTOs validados automaticamente

```php
<?php
declare(strict_types=1);

namespace App\Requests;

use NeoFramework\Core\Attributes\{Email, Length, ListOf, Rule, Sensitive};

final readonly class CreateUserRequest
{
    /**
     * @param list<string> $tags
     */
    public function __construct(
        #[Email] public string $email,
        #[Length(min: 8)] #[Sensitive] public string $password,
        #[Rule('between', [18, 120])] public int $age,
        #[Rule('in', [['pix', 'boleto']], message: 'Forma de pagamento inválida.')]
        public string $payment,
        #[ListOf('string')] public array $tags = [],
    ) {}
}
```

- `#[Email]` e `#[Length]` cobrem os casos mais comuns.
- `#[Rule]` (repetível) acessa todo o catálogo do motor (`date`, `url`, `ip`, `domain`, `uuid`, `regex`, `min`, `max`, `between`, `in`, etc.).
- `#[ListOf(...)]` valida listas tipadas de escalares ou DTOs aninhados.
- `#[Sensitive]` evita que o valor apareça em logs e marca o campo como `writeOnly: true` / `format: password` no OpenAPI.
- Parâmetros com valor padrão são opcionais; `BackedEnum` é hidratado e validado automaticamente.

## Mensagens de erro

Sem `message:`, o motor produz uma mensagem citando o **nome do campo**, nunca o valor recebido:

```text
age must be between 18 and 120
```

Isso impede que valores sensíveis (como senhas ou tokens) vazem em respostas públicas ou logs. Passar `message:` substitui integralmente a mensagem padrão.

## Escrevendo uma regra customizada

Qualquer atributo que implemente `NeoFramework\Core\Validation\ValidationRule` é reconhecido automaticamente pelo binder:

```php
<?php
declare(strict_types=1);

namespace App\Validation;

use Attribute;
use NeoFramework\Core\Validation\{RuleSpec, ValidationRule};

#[Attribute(Attribute::TARGET_PARAMETER)]
final readonly class Slug implements ValidationRule
{
    public function spec(): RuleSpec
    {
        return new RuleSpec('regex', ['/^[a-z0-9-]+$/'], 'Deve ser um slug válido.');
    }
}
```

## Regras de banco de dados (`uniqueDb` e `existsDb`)

`UniqueDb` e `ExistsDb` consultam via NeoORM Query e funcionam pelo nome em qualquer runtime:

```php
use App\Models\Generated\Tables;
use NeoFramework\Core\Attributes\Rule;

#[Rule('uniqueDb', [Tables::users(), Tables::users()->email])]
public string $email,

#[Rule('existsDb', [Tables::countries(), Tables::countries()->id])]
public int $countryId,
```

## Validação fora de um DTO

`NeoFramework\Core\Validator` valida arrays avulsos usando o mesmo motor e devolve erros no formato `array<string, list<string>>` (idêntico a `ValidationException::$errors` e ao Problem Details):

```php
use NeoFramework\Core\Attributes\Rule;
use NeoFramework\Core\Validator;

$result = (new Validator())->make(
    ['email' => $email, 'idade' => $idade],
    ['email' => 'email', 'idade' => new Rule('between', [18, 120])],
    ['email' => 'E-mail inválido.'],
);

if ($result->hasError()) {
    return $this->json(['errors' => $result->getErrors()], 422);
}
```

## Trocando o motor de validação

Implemente `NeoFramework\Core\Validation\ValidatorInterface` e registre em `Config/container.php`:

```php
return [
    NeoFramework\Core\Validation\ValidatorInterface::class => new MeuValidador(),
];
```

## Metadata compilada (`dto:cache`)

Em produção, pré-compile os metadados dos DTOs alcançáveis pelas rotas para eliminar varredura por Reflection a cada requisição (fundamental no PHP-FPM):

```bash
php neof dto:cache
php neof dto:clear
```

A descoberta percorre a tabela de rotas e segue DTOs aninhados e tipos declarados em `#[ListOf]`. Classes com valores padrão que `var_export` não consegue reconstruir (objetos que não sejam enums) ficam de fora do cache e continuam usando Reflection com segurança.
