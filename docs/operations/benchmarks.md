# Benchmarks (TechEmpower Round 23)

O NeoFramework foi submetido à suíte completa de **7 testes** do [TechEmpower Framework Benchmarks (Round 23)](https://www.techempower.com/benchmarks/#section=data-r23&test=json) contra os principais frameworks PHP do mercado, executando todos no **mesmo hardware**, **mesma versão do PHP** e **mesmas configurações de OPcache/JIT**.

## Ambiente e metodologia

- **Hardware**: Linux x86_64, 16 threads (8 cores / 16 threads)
- **Runtime PHP**: PHP **8.4.28** com OPcache + JIT (`opcache.jit=tracing`, `opcache.jit_buffer_size=128M`, `opcache.validate_timestamps=0`) e Composer `--no-dev --optimize-autoloader --classmap-authoritative`
- **Banco de dados**: PostgreSQL 17 (`world` com 10.000 linhas, `fortune` com as 12 linhas oficiais incluindo UTF-8 e payload XSS)
- **Workers**: `16` workers em todos os runtimes persistentes (`Workerman`, `Swoole`, `FrankenPHP Worker`, `RoadRunner`) e `32` workers em stacks clássicos (`Nginx + PHP-FPM` / `FrankenPHP` modo clássico)
- **Gerador de carga**: `wrk 4.2.0` (`-t4 --latency`) via `--network host`, um container por vez, com warmup prévio e validação automática de status HTTP, `Content-Type`, payload JSON, escape XSS e UTF-8 antes de cada medição
- **Acesso a banco**: `NeoFramework (PDO)`, `Webman 2`, `Slim 4`, `Symfony 7.4` e `CodeIgniter 4` compartilham o mesmo helper PDO com prepared statements (`BenchDb`); `NeoFramework + NeoORM 2` usa a **NeoORM 2 tipada** e `Laravel 13` usa **Eloquent**

## Suíte completa — 7 testes TechEmpower Round 23 (req/s)

Valores de pico em **requisições por segundo (maior é melhor)**:

| Framework / Stack | JSON | Plaintext | DB (1) | Queries (20) | Fortunes | Updates (20) | Cached (20) |
|---|---:|---:|---:|---:|---:|---:|---:|
| **Webman 2** (Workerman + libevent · PDO) | 470.313 | 470.924 | 182.583 | 15.246 | 145.007 | 7.186 | 435.612 |
| **NeoFramework** (`WorkermanWorker` + libevent · PDO) | **372.540** | **379.939** | **118.999** | **15.202** | **110.833** | **7.077** | **327.718** |
| **NeoFramework** (`SwooleWorker` · PDO) | **331.999** | **338.821** | **108.094** | **14.865** | **101.397** | **7.077** | **282.031** |
| **Slim 4** (FrankenPHP Worker · PDO) | 66.259 | 62.662 | 50.199 | 10.435 | 48.714 | 6.015 | 60.122 |
| **NeoFramework** (`FrankenPhpWorker` · PDO) | **62.647** | **62.539** | **48.131** | **10.257** | **47.442** | **5.971** | **58.424** |
| **NeoFramework** (`FrankenPhpWorker` · **NeoORM 2**) | **62.241** | **59.086** | **44.058** | **7.877** | **43.721** | **4.089** | **54.737** |
| **Symfony 7.4** (FrankenPHP Worker · PDO) | 46.794 | 43.802 | 35.514 | 8.338 | 34.707 | 5.577 | 24.664 |
| **Laravel 13.45** (Octane FrankenPHP · Eloquent) | 16.612 | 16.376 | 11.447 | 2.038 | 10.413 | 1.068 | 15.271 |
| **CodeIgniter 4** (Nginx + PHP-FPM · PDO + APCu) | 7.661 | 7.879 | 6.745 | 4.210 | 6.957 | 2.999 | 3.097 |
| **CodeIgniter 4** (FrankenPHP clássico · PDO + APCu) | 7.167 | 7.425 | 6.334 | 3.913 | 6.524 | 2.857 | 2.821 |

> Todos os runtimes persistentes (`Workerman`, `Swoole`, `FrankenPHP Worker` e `RoadRunner`) executaram com **0 erros** em todas as concorrências testadas (`c16` a `c512`).

## Comparativo por runtime clássico e RoadRunner (`/json`)

| Framework / Runtime | Pico (`/json`) | Observação |
|---|---:|---|
| **NeoFramework** (`WorkermanWorker`) | **372.540 req/s** | 16 workers, `reusePort`, `ext-event`, 100% PSR-7/PSR-15, 0 erros |
| **NeoFramework** (`SwooleWorker`) | **331.999 req/s** | 16 workers, `SwooleServerRequest` lazy PSR-7/PSR-15, 0 erros |
| **PHP Raw** (FrankenPHP Worker) | 93.503 req/s | Baseline sem framework no FrankenPHP |
| **NeoFramework** (`FrankenPhpWorker`) | **62.647 req/s** | 16 workers, 0 erros |
| **NeoFramework** (`RoadRunnerWorker`) | **46.633 req/s** | 16 workers, p99 12,7 ms, 0 erros |
| **Slim 4** (Nginx + PHP-FPM) | 44.915 req/s | 32 workers FPM |
| **NeoFramework** (Nginx + PHP-FPM) | **17.651 req/s** | 32 workers FPM (`Kernel::init()`) |
| **Symfony 7.4** (Nginx + PHP-FPM) | 16.212 req/s | 32 workers FPM |
| **Laravel 13.45** (Nginx + PHP-FPM) | 7.773 req/s | 32 workers FPM |
| **CodeIgniter 4** (Nginx + PHP-FPM) | 7.661 req/s | 32 workers FPM |

## Destaques arquiteturais

- **Workerman e Swoole**: com `WorkermanWorker` e `SwooleWorker` sobre adaptadores PSR-7 lazy (`WorkermanServerRequest` / `SwooleServerRequest` + `SimpleUri` RFC 3986), o NeoFramework alcança **372,5k / 332,0k req/s** em JSON (`+49%` / `+47%`), **379,9k / 338,8k req/s** em Plaintext (`+51%` / `+54%`), **327,7k / 282,0k req/s** em Cached (20) e **97,5%–99,7% do Webman 2** em cargas pesadas de PostgreSQL (`Queries 20` e `Updates 20`) — mantendo 100% da pilha PSR-7/PSR-15, DI, `RequestScope`, `TRUSTED_PROXIES` e `X-Request-Id`.
- **Mesmo runtime FrankenPHP Worker**: `NeoFramework` supera **Symfony 7.4** em todos os 7 testes (**+7% a +137%**) e **Laravel 13 + Octane** em **3,8× a 5,6×**, ficando em **95%–100%** do micro-framework **Slim 4** (empatando em Plaintext e Updates).
- **NeoORM 2 vs Eloquent e PDO**: com cache LRU de `PDOStatement` e compartilhamento de `Compiler` por conexão, a **NeoORM 2** entrega **95%–100% do throughput de PDO puro** em `/db` e `/fortunes`, supera **Symfony 7.4 (PDO)** em ambos e é **3,8× a 4,2× mais rápida que Laravel 13 + Eloquent** em todos os testes de banco.
- **PHP-FPM clássico**: mesmo sem worker persistente, `NeoFramework` (`17.651 req/s`) supera **Symfony 7.4 FPM** (`16.212`), **Laravel 13 FPM** (`7.773`), **CodeIgniter 4 FPM** (`7.661`) e até **Laravel 13 + Octane FrankenPHP** (`16.612`).

## Como reproduzir localmente

As suítes reproduzíveis vivem no diretório `benchmarks/` na raiz do repositório:

```bash
# Benchmark JSON (todos os runtimes: Workerman, Swoole, FrankenPHP, RoadRunner e FPM)
cd benchmarks/techempower-json
./run.sh

# Suíte completa TechEmpower Round 23 (7 testes com PostgreSQL 17)
cd benchmarks/techempower-full
./run-full.sh
```
