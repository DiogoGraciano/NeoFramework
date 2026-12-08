# Módulos do NeoFramework

Todos os módulos sob `packages/` são validados em conjunto pela mesma suíte de testes e distribuídos no pacote Packagist **`neoframework/neoframework`**.

| Diretório | Namespace | Responsabilidade | Dependência adicional (somente quando usado) |
|---|---|---|---|
| `packages/core` | `NeoFramework\Core` | Kernel HTTP, roteamento, validação/DTOs, OpenAPI 3.1, auth, filas, templates, Vite e CLI `neof` | Nenhuma (PHP 8.4+) |
| `packages/orm` | `Diogodg\Neoorm` | ORM relacional, query builder tipado, schema e migrações (`neoorm`) | `ext-pdo` |
| `packages/br-support` | `NeoFramework\BrSupport` | Validação e formatação de CPF, CNPJ (numérico e alfanumérico), CEP e DRE | Nenhuma (PHP puro) |
| `packages/image` | `NeoFramework\Image` | Resize, correção EXIF e conversão WebP via GD | `ext-gd`, `ext-exif` |
| `packages/opentelemetry` | `NeoFramework\OpenTelemetry` | Adapters de métricas e traces para OpenTelemetry | `open-telemetry/api` |
| `packages/roadrunner` | `NeoFramework\RoadRunner` | Worker HTTP PSR-7 do RoadRunner e `SessionBridge` | `spiral/roadrunner-http`, `nyholm/psr7` |

Consulte a documentação completa em [`docs/`](../docs) ou em [diogograciano.github.io/NeoFramework](https://diogograciano.github.io/NeoFramework/).
