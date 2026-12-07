# NeoFramework Monorepo

Monorepo oficial do ecossistema **NeoFramework** para PHP 8.4+, unificando o
Core, a NeoORM, os adapters opcionais e o skeleton de aplicação sob uma única
árvore Git, um `composer.json` raiz e um pipeline de CI compartilhado.

## Estrutura do repositório

| Diretório | Pacote Composer | Repositório de split (Packagist) |
|---|---|---|
| [`packages/core`](packages/core) | `diogodg/neoframework` | `DiogoGraciano/NeoFramework-Core` |
| [`packages/orm`](packages/orm) | `diogodg/neoorm` | `DiogoGraciano/NeoORM` |
| [`packages/roadrunner`](packages/roadrunner) | `diogodg/neoframework-roadrunner` | `DiogoGraciano/neoframework-roadrunner` |
| [`packages/opentelemetry`](packages/opentelemetry) | `diogodg/neoframework-opentelemetry` | `DiogoGraciano/neoframework-opentelemetry` |
| [`packages/image`](packages/image) | `diogodg/neoframework-image-gd` | `DiogoGraciano/neoframework-image-gd` |
| [`packages/br-support`](packages/br-support) | `diogodg/neoframework-br-support` | `DiogoGraciano/neoframework-br-support` |
| [`skeleton`](skeleton) | `neoframework/neoframework` | `DiogoGraciano/NeoFramework` |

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

> Antes de publicar uma tag estável `2.0.0` do skeleton no Packagist, remova o
> bloco `repositories` local de `skeleton/composer.json` assim que
> `diogodg/neoframework` e `diogodg/neoorm` estiverem publicados no Packagist.

## Documentação

- Guia e referência do Core (VitePress): [`packages/core/docs`](packages/core/docs)
  (`npm --prefix packages/core run docs:dev` / `docs:build`)
- Documentação estática da NeoORM: [`packages/orm/docs`](packages/orm/docs)

## Publicação e Subtree Split

O workflow [`.github/workflows/split.yml`](.github/workflows/split.yml) divide
cada pacote e o `skeleton/` para seus repositórios read-only individuais no
GitHub (consumidos pelo Packagist) a cada push em `main` ou criação de tag `v*`.

Para ativar o split automático no GitHub:

1. Crie um Personal Access Token (fine-grained ou classic) com permissão
   `contents: write` nos repositórios de destino.
2. Cadastre esse token no secret `MONOREPO_SPLIT_TOKEN` deste repositório.
3. Garanta que os repositórios de destino dos adapters opcionais
   (`neoframework-roadrunner`, `neoframework-opentelemetry`,
   `neoframework-image-gd`, `neoframework-br-support`) existam no GitHub.
