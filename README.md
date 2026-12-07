# NeoFramework

Monorepo oficial do ecossistema **NeoFramework** para PHP 8.4+ (testado em 8.4, 8.5 e 8.6),
publicado no Packagist como **`neoframework/neoframework`** e unificando o
Core, a NeoORM, os adapters opcionais e o skeleton de aplicação sob um único
repositório (`DiogoGraciano/NeoFramework`), um `composer.json` raiz e um
pipeline de CI compartilhado.

> Os antigos repositórios individuais `DiogoGraciano/NeoFramework-Core` e
> `DiogoGraciano/NeoORM` foram mantidos como arquivos públicos somente leitura;
> todo o histórico de commits deles foi preservado aqui.

## Instalação

```bash
composer require neoframework/neoframework
```

O pacote entrega o Core, a NeoORM e os adapters oficiais (substituindo os nomes
antigos `diogodg/neoframework`, `diogodg/neoorm` e `diogodg/neoframework-*` via
`replace`), além dos binários `vendor/bin/neof` e `vendor/bin/neoorm`.

Adapters que dependem de SDKs ou extensões externas só exigem instalar a
dependência correspondente quando usados:

- **S3 (`FileStorage`):** `league/flysystem-aws-s3-v3`
- **Imagens (`GdImageProcessor`):** extensão PHP `ext-gd`
- **OpenTelemetry:** `open-telemetry/api`
- **RoadRunner:** `spiral/roadrunner-http` e `nyholm/psr7`

## Estrutura do repositório

| Diretório | Pacote interno (`replace`) | Responsabilidade |
|---|---|---|
| [`packages/core`](packages/core) | `diogodg/neoframework` | Kernel HTTP, roteamento, validação, filas e CLI `neof` |
| [`packages/orm`](packages/orm) | `diogodg/neoorm` | ORM relacional, query builder tipado, schema e migrações (`neoorm`) |
| [`packages/roadrunner`](packages/roadrunner) | `diogodg/neoframework-roadrunner` | Worker HTTP do RoadRunner e bridge de sessão |
| [`packages/opentelemetry`](packages/opentelemetry) | `diogodg/neoframework-opentelemetry` | Métricas e traces OpenTelemetry |
| [`packages/image`](packages/image) | `diogodg/neoframework-image-gd` | Resize, EXIF e reencode WebP via GD |
| [`packages/br-support`](packages/br-support) | `diogodg/neoframework-br-support` | Utilitários de CPF, CNPJ, CEP e DRE |
| [`skeleton`](skeleton) | `neoframework/skeleton` | Esqueleto inicial de aplicação NeoFramework (uso local/referência) |

## Desenvolvimento local

Todos os serviços (PHP 8.4, PostgreSQL 17, MySQL 8, Redis, MinIO e runtimes
persistentes FPM/FrankenPHP/RoadRunner/Swoole) sobem a partir do
[`docker-compose.yml`](docker-compose.yml) na raiz:

```bash
docker compose build php fpm
docker compose build roadrunner swoole
docker compose up -d php postgres mysql redis minio
docker compose exec php composer install
```

### Scripts principais

```bash
# Valida todos os composer.json (raiz, pacotes e skeleton)
composer validate:packages

# Estilo (PHP CS Fixer) e análise estática (PHPStan Core + NeoORM)
composer test:style
composer test:types

# Testes unitários e funcionais
composer test:orm:unit
composer test:core
composer test:all

# Integração da NeoORM (PostgreSQL e MySQL)
composer test:orm:integration

# Cobertura e mutação do Core
composer test:core:coverage
composer test:core:mutation

# Runtimes persistentes (requer fpm, nginx, frankenphp, roadrunner e swoole ativos)
composer test:core:runtime
```

### Skeleton de aplicação

O diretório [`skeleton/`](skeleton) usa path repository apontando para
`../packages/*`, então `composer install` dentro dele resolve automaticamente
todos os pacotes locais por symlink:

```bash
cd skeleton
composer install
php neof about --json
```

## Documentação

- Guia e referência do Core (VitePress): [`packages/core/docs`](packages/core/docs)
  (`npm --prefix packages/core run docs:dev` / `docs:build`)
- Documentação estática da NeoORM: [`packages/orm/docs`](packages/orm/docs)
