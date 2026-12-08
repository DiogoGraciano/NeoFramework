---
layout: home

hero:
  name: NeoFramework
  text: PHP previsível, do request ao deploy.
  tagline: Framework HTTP, ORM tipado e ecossistema completo para PHP 8.4+ construído sobre PSR-3, PSR-7, PSR-11, PSR-14, PSR-15 e PSR-17.
  actions:
    - theme: brand
      text: Começar agora
      link: /guide/getting-started
    - theme: alt
      text: Conhecer a NeoORM
      link: /orm/
    - theme: alt
      text: Ver no GitHub
      link: https://github.com/DiogoGraciano/NeoFramework

features:
  - icon: ⟶
    title: HTTP moderno sobre PSRs
    details: Rotas por atributos ou programáticas, mensagens PSR-7 imutáveis, middleware PSR-15, DTOs tipados com validação e geração nativa de OpenAPI 3.1.
  - icon: ⊞
    title: NeoORM com consultas tipadas
    details: Data mapper para PostgreSQL, MySQL e SQLite 3 com geração de tipos, query builder imutável, transações com savepoints e migrações versionadas com rollback.
  - icon: ◈
    title: Segurança por padrão
    details: CSRF, CORS, headers de segurança e CSP, auto-escape em templates, rate limiting (Redis Lua / sliding window), URLs assinadas, criptografia AES-256-CBC+HMAC e guards de sessão, Bearer e JWT.
  - icon: ∿
    title: Pronto para runtimes persistentes
    details: O mesmo ciclo de aplicação atende PHP-FPM, FrankenPHP, RoadRunner e Swoole com isolamento por RequestScope e reset explícito de serviços.
  - icon: ⌘
    title: CLI, testes e observabilidade
    details: CLI neof para geração de código, caches de produção, filas, agendamentos e diagnóstico; testes HTTP em memória, fakes completos, métricas e OpenTelemetry.
  - icon: ⊕
    title: Ecossistema modular via Composer
    details: Instale neoframework/core (ou neoframework/orm) e adicione módulos opcionais como neoframework/roadrunner, neoframework/opentelemetry e neoframework/image-gd com suas dependências resolvidas automaticamente.
---

## Mapa da documentação

- **Primeiros passos:** comece pela [instalação e criação de projeto](/guide/getting-started), conheça a [estrutura da aplicação](/guide/project-structure), [configuração](/guide/configuration) e [injeção de dependências](/guide/container).
- **Camada web e APIs:** entenda o [ciclo HTTP](/guide/http-lifecycle), [controllers](/guide/controllers), [roteamento](/reference/routing), [validação e DTOs](/reference/validation), [OpenAPI 3.1](/reference/openapi), [autenticação](/reference/auth) e [respostas/streaming](/reference/responses).
- **Views, filas e serviços:** trabalhe com [templates e Vite](/guide/views-assets), [segurança](/guide/security), [cache, sessão, e-mail e logs](/guide/services), [filas e agendamentos](/guide/queues-scheduling) e [utilitários](/guide/utilities).
- **Banco de dados:** acesse o manual completo da [NeoORM](/orm/) (schema, codegen, consultas tipadas e migrações para PostgreSQL, MySQL e SQLite 3).
- **Módulos e operação:** explore os [módulos oficiais](/modules/), [referência da CLI `neof`](/reference/cli), [eventos](/operations/events), [observabilidade](/operations/observability), [testes](/operations/testing), [runtimes persistentes](/operations/runtimes) e [benchmarks](/operations/benchmarks).
