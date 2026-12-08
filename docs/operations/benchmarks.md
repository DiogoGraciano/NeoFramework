---
aside: false
sidebar: false
pageClass: benchmarks-page
---

# Benchmarks (TechEmpower Round 23)

O NeoFramework foi submetido à suíte completa de **7 testes** do [TechEmpower Framework Benchmarks (Round 23)](https://www.techempower.com/benchmarks/#section=data-r23&test=json) contra os principais frameworks **PHP** (`Webman 2`, `Hyperf 3.2`, `Slim 4`, `Symfony 7.4`, `Laravel 13`, `CodeIgniter 4`) e contra os frameworks compilados oficiais **Laravel Rust** (`laravel-rust 0.3.0`) e **Laravel Go** (`go.laravel.com v0.3.0`), executando todos no **mesmo hardware**, com **coleta simultânea de CPU (%) e memória (MiB)** diretamente via Linux `cgroup v2`.

<BenchmarkDashboard />

## Ambiente e metodologia

- **Hardware**: Linux x86_64 · **AMD Ryzen 7 5700X3D** (8 cores / 16 threads) · 31 GiB RAM
- **Runtime PHP**: PHP **8.4.28** com OPcache + JIT (`opcache.jit=tracing`, `opcache.jit_buffer_size=128M`, `opcache.validate_timestamps=0`) e Composer `--no-dev --optimize-autoloader --classmap-authoritative`
- **Runtimes compilados**:
  - **Laravel Rust**: `laravel-rust v0.3.0`, Rust **1.99** (`--release`, `lto="thin"`, `mimalloc`), rotas stateless (`routing.routes(...)`), pool PostgreSQL de 64 conexões
  - **Laravel Go**: `go.laravel.com v0.3.0`, Go **1.27** (`CGO_ENABLED=0`), rotas stateless (`Routes.Bare`), pool `pgx v5` de 64 conexões
- **Banco de dados**: PostgreSQL 17 (`world` com 10.000 linhas, `fortune` com as 12 linhas oficiais incluindo UTF-8 e payload XSS, `max_connections=400`, `shared_buffers=256MB`, `synchronous_commit=off`)
- **Workers PHP**: `16` workers em todos os runtimes persistentes (`Workerman`, `Swoole`, `Hyperf`, `FrankenPHP Worker`, `RoadRunner`) e `32` workers nos stacks clássicos (`Nginx + PHP-FPM` / `FrankenPHP` modo clássico)
- **Gerador de carga**: `wrk 4.2.0` (`-t4 -c64/-c256 -d5s --latency`) via `--network host`, um container por vez, com warmup prévio (`2s`) e validação automática de status HTTP, `Content-Type`, payload JSON, escape XSS e UTF-8 antes de cada medição
- **Telemetria de CPU e Memória (`cgroup v2`)**: amostrada a cada `250 ms` diretamente de `/sys/fs/cgroup/system.slice/docker-<id>.scope/{cpu.stat,memory.current,memory.stat}` (`< 0,1%` de overhead). Memória reporta o *working set* (`memory.current - inactive_file`, mesma métrica do `docker stats`); CPU reporta uso total multi-thread (`100%` = 1 vCPU; `1600%` = 16 threads saturadas), registrado na concorrência vencedora de cada teste
- **Acesso a banco**: `NeoFramework (PDO)`, `Webman 2`, `Hyperf 3.2`, `Slim 4`, `Symfony 7.4` e `CodeIgniter 4` compartilham o mesmo helper PDO com prepared statements (`BenchDb`); `NeoFramework + NeoORM 2` usa a **NeoORM 2 tipada**; `Laravel 13 PHP` usa **Eloquent**; `Laravel Rust` usa `laravel::db::query!` e `Laravel Go` usa `go.laravel.com/db`

> Todos os runtimes persistentes (`Workerman`, `Swoole`, `Hyperf`, `FrankenPHP Worker`, `Laravel Rust` e `Laravel Go`) executaram com **0 erros** em todas as concorrências testadas (`c64` e `c256`).

## Swoole Coroutines — Carga I/O-bound (5 ms)

Além da suíte TechEmpower (CPU + PostgreSQL local de sub-milissegundo), o `SwooleWorker` oferece modo assíncrono opt-in (`enable_coroutine => true`) com `SWOOLE_HOOK_ALL`, `c_stack_size = 512 KiB`, sessão isolada por corrotina (`FileSessionStore` / `InMemorySessionStore`) e pool de conexões por corrotina (`CoroutinePdoPool`) — preservando 100% da pilha PSR-7/11/14/15:

| Modo (`SwooleWorker`, 16 workers, `c256`, 5 ms I/O simulado) | Throughput | Ganho | Isolamento |
|---|---:|---:|---|
| Síncrono (`enable_coroutine => false`) | 3.114 req/s | 1,0× | 1 requisição por worker |
| **Corrotinas (`enable_coroutine => true`)** | **45.443 req/s** | **14,6×** | **100/100 intercaladas, 0 vazamentos de escopo/sessão** |

## Comparativo por runtime clássico e RoadRunner (`/json`)

| Framework / Runtime | Pico (`/json`) | Observação |
|---|---:|---|
| **NeoFramework** (`WorkermanWorker`) | **448.444 req/s** | 16 workers, `reusePort`, `ext-event`, 100% PSR-7/11/14/15, 0 erros |
| **Laravel Rust** (`laravel-rust 0.3.0`) | 423.239 req/s | Rust 1.99, Tokio + Axum + `mimalloc`, RAM pico 74,9 MiB |
| **NeoFramework** (`SwooleWorker`) | **416.952 req/s** | 16 workers, `SWOOLE_BASE`, PSR-7/15 lazy, 0 erros |
| **Laravel Go** (`go.laravel.com v0.3.0`) | 212.117 req/s | Go 1.27, `net/http` + `pgx v5`, RAM idle 12,8 MiB |
| **Hyperf 3.2** (Swoole Coroutines) | 197.848 req/s | 16 workers, DI + AOP, `c_stack_size = 512 KiB`, 0 erros |
| **PHP Raw** (FrankenPHP Worker) | 93.503 req/s | Baseline sem framework no FrankenPHP |
| **NeoFramework** (`FrankenPhpWorker`) | **64.058 req/s** | 16 workers, 0 erros |
| **NeoFramework** (`RoadRunnerWorker`) | **46.633 req/s** | 16 workers, p99 12,7 ms, 0 erros |
| **Slim 4** (Nginx + PHP-FPM) | 44.915 req/s | 32 workers FPM |
| **NeoFramework** (Nginx + PHP-FPM) | **17.651 req/s** | 32 workers FPM (`Kernel::init()`) |
| **Symfony 7.4** (Nginx + PHP-FPM) | 16.212 req/s | 32 workers FPM |
| **Laravel 13.45** (Nginx + PHP-FPM) | 7.773 req/s | 32 workers FPM |
| **CodeIgniter 4** (Nginx + PHP-FPM) | 7.660 req/s | 32 workers FPM |

## Destaques arquiteturais

- **NeoFramework vs Webman 2 (PHP de topo)**: com `WorkermanPsr7Request` nativo, plano compilado de rotas estáticas, `Response` com stream lazy e `RequestScope` com slots tipados, o `NeoFramework (WorkermanWorker)` atinge **96,2%–97,7% do Webman 2** em Plaintext (`452,6k`), JSON (`448,4k`), Cached (`425,8k`) e Fortunes (`142,0k`), **lidera em `Queries (20)` (`15.776 req/s`) e `Updates (20)` (`7.218 req/s`)**, e consome **43% menos RAM idle (`77,5` vs `136,3 MiB`) e 20% menos RAM pico (`212,4` vs `266,7 MiB`)** — mantendo 100% de PSR-7/11/14/15, observabilidade e segurança.
- **PHP persistente vs Laravel Rust e Laravel Go**: em throughput bruto e cargas PostgreSQL, `NeoFramework (WorkermanWorker)` **supera o Laravel Rust oficial nos 7 testes** (`+6,3%` Plaintext, `+6,0%` JSON, `+10,5%` Cached, `+24,6%` Queries 20, `+24,8%` Updates 20) com menor CPU médio (`540%` vs `605%`), e entrega **1,4× a 2,1× o throughput do Laravel Go** com `33%` menos CPU (`540%` vs `812%`). Em contrapartida, os binários nativos de processo único brilham em pegada de memória: **Laravel Rust (`29,7 MiB` idle / `74,9 MiB` pico)** e **Laravel Go (`12,8 MiB` idle / `88,5 MiB` pico)** usam ~2,4×–2,8× menos RAM no pico do que 16 processos PHP-CLI.
- **NeoFramework vs Hyperf 3.2**: `NeoFramework (WorkermanWorker)` entrega **2,27× a 2,53×** mais throughput em JSON, Plaintext e Cached (`448k–453k` vs `189k–198k`), **1,55×–1,57×** em DB/Fortunes, usando **41% menos CPU médio (`540%` vs `922%`)** e **31% menos RAM pico (`212,4` vs `307,2 MiB`)**.
- **Mesmo runtime FrankenPHP Worker**: `NeoFramework` empata com o micro-framework **Slim 4** (`64,4k` vs `64,4k` Plaintext; `5.942` vs `5.943` Updates), supera **Symfony 7.4** em todos os 7 testes (`+8%` a `+147%`) e supera **Laravel 13 PHP + Octane** em **3,9× a 6,3×**, consumindo **36% menos RAM pico** (`336,5` vs `527,4 MiB`).
- **NeoORM 2 vs Eloquent**: com cache LRU de `PDOStatement` e compartilhamento de `Compiler` por conexão, a **NeoORM 2** entrega **~90%–93% do throughput de PDO puro** em `/db` e `/fortunes`, supera **Symfony 7.4 (PDO)** em ambos e é **3,7× a 4,8× mais rápida que Laravel 13 + Eloquent** em todos os testes de banco, usando **41% menos RAM**.

## Como reproduzir localmente

As suítes reproduzíveis vivem no diretório `benchmarks/` na raiz do repositório:

```bash
# Suíte completa TechEmpower Round 23 (13 stacks incluindo Laravel Rust, Laravel Go,
# Hyperf 3.2 e coleta de CPU/Memória via Linux cgroup v2)
cd benchmarks/techempower-full
./run-full.sh

# Rodar apenas alvos específicos (sem rebuild) e atualizar summary-full.json
./run-full.sh --run-only --only laravel-rust,laravel-go,neoframework-workerman

# Re-exportar os dados para o painel interativo da documentação
python3 export-docs-data.py
```
