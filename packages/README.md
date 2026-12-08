# Módulos do NeoFramework

Todos os módulos sob `packages/` são mantidos e validados em conjunto neste monorepo e distribuídos como pacotes independentes no Packagist (via subtree split automatizado em [`.github/workflows/split.yml`](../.github/workflows/split.yml)).

Ao instalar qualquer pacote opcional via `composer require`, o Composer resolve automaticamente todas as dependências e extensões PHP exigidas pelo módulo.

| Diretório | Pacote Packagist | Namespace | Responsabilidade | Dependências instaladas pelo Composer |
|---|---|---|---|---|
| `packages/core` | `neoframework/core` | `NeoFramework\Core` | Kernel HTTP, roteamento, validação/DTOs, OpenAPI 3.1, auth, filas, templates, Vite e CLI `neof` | `neoframework/orm` e dependências do Core |
| `packages/orm` | `neoframework/orm` | `Diogodg\Neoorm` | ORM relacional, query builder tipado, schema e migrações (`neoorm`) | `ext-pdo`, `ext-json`, `ext-mbstring` |
| `packages/image` | `neoframework/image-gd` | `NeoFramework\Image` | Resize, correção EXIF e conversão WebP via GD | `neoframework/core`, `ext-gd`, `ext-exif` |
| `packages/opentelemetry` | `neoframework/opentelemetry` | `NeoFramework\OpenTelemetry` | Adapters de métricas e traces para OpenTelemetry | `neoframework/core`, `open-telemetry/api` |
| `packages/roadrunner` | `neoframework/roadrunner` | `NeoFramework\RoadRunner` | Worker HTTP PSR-7 do RoadRunner e `SessionBridge` | `neoframework/core`, `spiral/roadrunner-http`, `nyholm/psr7` |

Consulte a documentação completa em [`docs/`](../docs) ou em [diogograciano.github.io/NeoFramework](https://diogograciano.github.io/NeoFramework/).
