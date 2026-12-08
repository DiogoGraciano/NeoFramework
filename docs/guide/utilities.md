# Utilitários e helpers

O Core oferece utilitários focados e sem estado sob `NeoFramework\Core\Support` e um conjunto mínimo de helpers globais.

## Helpers globais

Carregados automaticamente pelo Composer (`packages/core/src/helpers.php`):

| Função | Descrição |
|---|---|
| `env(string $key, mixed $default = null): mixed` | Lê variável de ambiente convertendo literais (`true`, `false`, `null`, `empty`). Use apenas em `Config/*.php`. |
| `config(string $key, mixed $default = null): mixed` | Lê valor da configuração tipada usando notação com ponto (ex.: `config('app.environment')`). |
| `route(string $name, array $parameters = [], array $query = []): string` | Gera caminho relativo de uma rota nomeada, validando constraints. |
| `route_url(string $name, array $parameters = [], array $query = []): string` | Gera URL absoluta de uma rota nomeada (requer `app.url`). |
| `signed_route(string $name, array $parameters = [], array $query = [], ?int $expiresInSeconds = null): string` | Gera caminho assinado com HMAC-SHA256 e expiração opcional. |

## `Support\Str`

Operações puras de texto, sem dependência de configuração ou estado global:

```php
use NeoFramework\Core\Support\Str;

Str::slug('Café com Leite & Açúcar'); // 'cafe-com-leite-acucar'
Str::onlyNumbers('(11) 98765-4321');  // '11987654321'
Str::isBase64('SGVsbG8=');            // true
Str::decodeUnicodeUrl('%u00E9');      // 'é'
```

## `Support\Date`

Parsing estrito e formatação explícita de datas (sem adivinhar locale):

```php
use NeoFramework\Core\Support\Date;

$dt = Date::parse('08/12/2026', 'd/m/Y', new \DateTimeZone('America/Sao_Paulo'));
Date::toSqlDate($dt);                   // '2026-12-08'
Date::toSqlDateTime($dt);               // '2026-12-08 00:00:00'
Date::format($dt, 'd/m/Y');             // '08/12/2026'
Date::localized($dt, 'pt_BR');          // '8 de dez. de 2026'
```

`Date::parse()` lança `InvalidArgumentException` se o valor não corresponder exatamente ao formato informado (inclusive datas impossíveis como `31/02/2026`).

## `Support\Money`

Objeto de valor imutável que armazena valores monetários na **menor unidade da moeda** (centavos), evitando erros de ponto flutuante:

```php
use NeoFramework\Core\Support\Money;

$preco = Money::fromDecimal('199.90', 'BRL');
$frete = Money::ofMinor(1500, 'BRL'); // R$ 15,00
$total = $preco->add($frete);

$total->minorAmount;       // 21490
$total->currency;          // 'BRL'
$total->format('pt_BR');   // 'R$ 214,90'
```

`fromDecimal()` recusa arredondamento implícito (mais casas decimais do que a moeda suporta) e `add()` exige moedas idênticas.

## `Support\Id`, `Support\Path`, `Support\ProjectRoot` e `Support\UserAgent`

```php
use NeoFramework\Core\Support\{Id, Path, ProjectRoot, UserAgent};

// Identificador aleatório criptograficamente seguro em hexadecimal
$token = Id::randomHex(16); // 32 caracteres hex

// Normaliza caminhos relativos e lança InvalidArgumentException se tentar escapar com '../'
$safe = Path::normalizeRelative('avatars/./2026/foto.png');

// Raiz resolvida da aplicação (pode ser fixada via ProjectRoot::set() ou env NEOFRAMEWORK_ROOT)
$root = ProjectRoot::path();

// Detecção simples de dispositivo móvel a partir do User-Agent
$mobile = UserAgent::isMobile($request->getHeaderLine('User-Agent'));
```

Para validação e formatação de documentos brasileiros (`CPF`, `CNPJ`, `CEP` e `DRE`), veja o módulo [BR Support](/modules/br-support).
