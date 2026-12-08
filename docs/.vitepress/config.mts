import { defineConfig } from 'vitepress'

const repoName = process.env.GITHUB_REPOSITORY?.split('/')[1] ?? 'NeoFramework'
const base = process.env.GITHUB_ACTIONS ? `/${repoName}/` : '/'

export default defineConfig({
  lang: 'pt-BR',
  title: 'NeoFramework',
  description: 'Framework HTTP, ORM tipado e ecossistema completo para PHP 8.4+, construído sobre PSRs.',
  base,
  cleanUrls: true,
  lastUpdated: true,
  head: [
    ['meta', { name: 'theme-color', content: '#0b1020' }],
    ['meta', { property: 'og:title', content: 'NeoFramework — Documentação' }],
    ['meta', { property: 'og:description', content: 'Framework HTTP, NeoORM tipado e módulos oficiais para PHP 8.4+.' }],
    ['link', { rel: 'icon', href: `${base}favicon.svg` }],
  ],
  themeConfig: {
    logo: '/favicon.svg',
    siteTitle: 'NeoFramework',
    nav: [
      { text: 'Guia', link: '/guide/getting-started', activeMatch: '^/guide/' },
      { text: 'Referência', link: '/reference/routing', activeMatch: '^/reference/' },
      { text: 'NeoORM', link: '/orm/', activeMatch: '^/orm/' },
      { text: 'Módulos', link: '/modules/', activeMatch: '^/modules/' },
      { text: 'Operação', link: '/operations/events', activeMatch: '^/operations/(?!benchmarks)' },
      { text: 'Benchmarks', link: '/operations/benchmarks', activeMatch: '^/operations/benchmarks' },
    ],
    sidebar: [
      {
        text: 'Fundamentos',
        collapsed: false,
        items: [
          { text: 'Comece aqui', link: '/guide/getting-started' },
          { text: 'Estrutura do projeto', link: '/guide/project-structure' },
          { text: 'Configuração', link: '/guide/configuration' },
          { text: 'Injeção de dependências', link: '/guide/container' },
          { text: 'Ciclo HTTP', link: '/guide/http-lifecycle' },
          { text: 'Controllers e respostas', link: '/guide/controllers' },
          { text: 'Views, templates e Vite', link: '/guide/views-assets' },
          { text: 'Segurança', link: '/guide/security' },
          { text: 'Cache, sessão, e-mail e logs', link: '/guide/services' },
          { text: 'Filas e agendamentos', link: '/guide/queues-scheduling' },
          { text: 'Utilitários e helpers', link: '/guide/utilities' },
        ],
      },
      {
        text: 'Referência HTTP e CLI',
        collapsed: false,
        items: [
          { text: 'Roteamento', link: '/reference/routing' },
          { text: 'Validação e DTOs', link: '/reference/validation' },
          { text: 'OpenAPI 3.1', link: '/reference/openapi' },
          { text: 'Respostas e streaming', link: '/reference/responses' },
          { text: 'Autenticação e autorização', link: '/reference/auth' },
          { text: 'Rate limiting', link: '/reference/rate-limiting' },
          { text: 'Uploads e storage', link: '/reference/uploads' },
          { text: 'CLI (neof)', link: '/reference/cli' },
        ],
      },
      {
        text: 'NeoORM',
        collapsed: false,
        items: [
          { text: 'Visão geral', link: '/orm/' },
          { text: 'Schema, tipos e seeders', link: '/orm/schema' },
          { text: 'Consultas e transações', link: '/orm/queries' },
          { text: 'Migrações', link: '/orm/migrations' },
          { text: 'Referência da NeoORM', link: '/orm/reference' },
        ],
      },
      {
        text: 'Módulos Oficiais',
        collapsed: false,
        items: [
          { text: 'Visão geral', link: '/modules/' },
          { text: 'Antivírus ClamAV', link: '/modules/clamav' },
          { text: 'Broadcasting (SSE/Mercure/WS)', link: '/modules/broadcast' },
          { text: 'Busca Full-Text', link: '/modules/search' },
          { text: 'Cliente HTTP', link: '/modules/http-client' },
          { text: 'Feature Flags', link: '/modules/features' },
          { text: 'Filas AMQP (RabbitMQ)', link: '/modules/queue-amqp' },
          { text: 'Filas AWS SQS', link: '/modules/queue-sqs' },
          { text: 'Filas em Banco (PDO)', link: '/modules/queue-database' },
          { text: 'Imagens (GD)', link: '/modules/image' },
          { text: 'Imagens (Imagick)', link: '/modules/image-imagick' },
          { text: 'Inertia.js', link: '/modules/inertia' },
          { text: 'Inspector (Observabilidade)', link: '/modules/inspector' },
          { text: 'Internacionalização (i18n)', link: '/modules/i18n' },
          { text: 'Lock e Idempotência', link: '/modules/lock' },
          { text: 'Notificações', link: '/modules/notifications' },
          { text: 'OAuth2, 2FA e Passkeys', link: '/modules/oauth' },
          { text: 'OpenTelemetry', link: '/modules/opentelemetry' },
          { text: 'RoadRunner', link: '/modules/roadrunner' },
          { text: 'Serializer e Resources', link: '/modules/serializer' },
          { text: 'Tinker (REPL)', link: '/modules/tinker' },
          { text: 'Transportes HTTP de E-mail', link: '/modules/mailer-transports' },
          { text: 'Webhooks', link: '/modules/webhooks' },
          { text: 'Workflow e Estados', link: '/modules/workflow' },
        ],
      },
      {
        text: 'Operação e Qualidade',
        collapsed: false,
        items: [
          { text: 'Eventos (PSR-14)', link: '/operations/events' },
          { text: 'Observabilidade', link: '/operations/observability' },
          { text: 'Testes e fakes', link: '/operations/testing' },
          { text: 'Runtimes persistentes', link: '/operations/runtimes' },
          { text: 'Benchmarks (TechEmpower R23)', link: '/operations/benchmarks' },
          { text: 'Compatibilidade e SemVer', link: '/operations/compatibility' },
        ],
      },
    ],
    socialLinks: [
      { icon: 'github', link: 'https://github.com/DiogoGraciano/NeoFramework' },
    ],
    search: {
      provider: 'local',
      options: {
        translations: {
          button: {
            buttonText: 'Buscar na documentação',
            buttonAriaLabel: 'Buscar na documentação',
          },
          modal: {
            noResultsText: 'Nenhum resultado encontrado para',
            resetButtonTitle: 'Limpar busca',
            footer: {
              selectText: 'selecionar',
              navigateText: 'navegar',
              closeText: 'fechar',
            },
          },
        },
      },
    },
    outline: { label: 'Nesta página', level: [2, 3] },
    docFooter: {
      prev: 'Página anterior',
      next: 'Próxima página',
    },
    darkModeSwitchLabel: 'Tema',
    sidebarMenuLabel: 'Menu',
    returnToTopLabel: 'Voltar ao topo',
    lastUpdated: {
      text: 'Atualizado em',
    },
    editLink: {
      pattern: 'https://github.com/DiogoGraciano/NeoFramework/edit/main/docs/:path',
      text: 'Editar esta página no GitHub',
    },
    footer: {
      message: 'Distribuído sob a licença MIT.',
      copyright: 'Copyright © 2026 Diogo Graciano',
    },
  },
})
