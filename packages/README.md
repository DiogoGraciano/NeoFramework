# Pacotes oficiais

O monorepo mantém o Core, a NeoORM e os adapters opcionais sob `packages/` para
que a mesma suíte valide tudo em conjunto antes de qualquer publicação ou split.
Cada diretório possui `composer.json` próprio, sem dependência circular.

| Diretório | Pacote Composer | Responsabilidade | Dependência obrigatória |
|---|---|---|---|
| `packages/core` | `diogodg/neoframework` | kernel HTTP, roteamento, validação, filas, CLI `neof` | PHP 8.4+, `diogodg/neoorm` |
| `packages/orm` | `diogodg/neoorm` | ORM, query builder tipado, schema e migrações (`neoorm`) | PHP 8.4+, `ext-pdo` |
| `packages/roadrunner` | `diogodg/neoframework-roadrunner` | worker HTTP do RoadRunner e bridge de sessão | Core, RoadRunner, PSR-7 |
| `packages/opentelemetry` | `diogodg/neoframework-opentelemetry` | métricas e traces OTel | Core, API OTel |
| `packages/image` | `diogodg/neoframework-image-gd` | resize, EXIF e reencode WebP | Core, `ext-gd`, `ext-exif` |
| `packages/br-support` | `diogodg/neoframework-br-support` | CPF, CNPJ, CEP e DRE | PHP apenas |

O Core não requer nenhum dos adapters opcionais. Na raiz do monorepo todos os
pacotes são carregados pelo `composer.json` raiz (`replace`), enquanto aplicações
baseadas em `skeleton/` ou instaladas via Packagist escolhem apenas os pacotes de
que precisam.
