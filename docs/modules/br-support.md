# BR Support

Helpers brasileiros sem estado e sem dependências externas para validação e formatação de **CPF**, **CNPJ** (incluindo o novo formato alfanumérico), **CEP** e **DRE**.

## Uso

```php
use NeoFramework\BrSupport\{Cep, Cnpj, Cpf, Dre};

// CPF (verifica dígitos verificadores e rejeita sequências repetidas)
Cpf::isValid('529.982.247-25'); // true
Cpf::format('52998224725');     // '529.982.247-25'

// CNPJ numérico e CNPJ alfanumérico (IN RFB nº 2.229/2024)
Cnpj::isValid('11.222.333/0001-81'); // true
Cnpj::format('11222333000181');      // '11.222.333/0001-81'
Cnpj::isValid('12.ABC.345/01DE-35'); // validação completa do formato alfanumérico

// CEP (validação estrutural e formatação)
Cep::isValid('01001-000'); // true
Cep::format('01001000');   // '01001-000'

// DRE (validação estrutural de códigos hierárquicos e formatação)
Dre::isValid('1.2.3.10'); // true
Dre::format('12310');     // '1.2.3.10'
```

## Observações

- `Cpf` e `Cnpj` verificam os dígitos verificadores reais (módulo 11; no CNPJ alfanumérico segue o cálculo `ASCII - 48` da IN RFB nº 2.229/2024).
- `Cep` e `Dre` validam formato e estrutura localmente — não fazem chamadas de rede nem consultam serviços externos.
- Os métodos `format()` lançam `InvalidArgumentException` quando recebem entrada fora do padrão esperado.
