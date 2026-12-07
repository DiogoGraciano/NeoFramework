import { existsSync, rmSync, writeFileSync } from 'node:fs'
import { resolve } from 'node:path'
import { fileURLToPath } from 'node:url'
import { defineConfig } from 'vite'
import tailwindcss from '@tailwindcss/vite'

// package.json tem "type": "module", então este arquivo é ESM e não há __dirname.
const projectRoot = fileURLToPath(new URL('.', import.meta.url))

/** Subdiretório de public/ escrito pelo build. Espelha 'build_path' em Config/vite.config.php. */
const BUILD_DIR = 'build'

/** Lido por NeoFramework\Core\Vite. Fica na raiz, fora do docroot. */
const HOT_FILE = resolve(projectRoot, 'hot')

/** Entradas. Mantenha em sincronia com 'entrypoints' em Config/vite.config.php. */
const INPUT = [
  'resources/css/app.css',
  'resources/js/app.js',
]

/**
 * Mantém o arquivo `hot`, que é como o PHP sabe que o dev server está no ar.
 *
 * Ele fica na raiz do projeto, e não em Cache/: esse diretório é criado em tempo
 * de execução pelo PHP-FPM (Template e PHP-DI escrevem lá) e um diretório criado
 * antes pelo node, com outro dono, desliga os dois em silêncio.
 */
function neoframeworkHot() {
  let removed = false

  const remove = () => {
    if (removed) return
    removed = true
    rmSync(HOT_FILE, { force: true })
  }

  return {
    name: 'neoframework:hot',

    config(_userConfig, { command }) {
      // Todo build invalida um `hot` deixado para trás por um dev server que
      // morreu sem rodar os handlers de saída (kill -9, crash).
      if (command === 'build' && existsSync(HOT_FILE)) {
        rmSync(HOT_FILE, { force: true })
      }

      return {
        // base só existe no build: é ela que faz o Rollup reescrever url() do
        // CSS para /build/assets/… . Com o padrão '/' os assets apontariam para
        // /assets/…, que é o diretório de UPLOADS de usuário. No dev server a
        // base é '/' e as URLs saem do arquivo `hot`.
        base: command === 'build' ? `/${BUILD_DIR}/` : '/',
      }
    },

    configureServer(server) {
      removed = false

      // 'listening' é o primeiro momento em que address() tem a porta real. Usar
      // server.config.server.port erraria sempre que a porta estivesse ocupada e
      // o Vite tivesse caído para a seguinte.
      server.httpServer?.once('listening', () => {
        const address = server.httpServer.address()

        if (!address || typeof address === 'string') return

        const protocol = server.config.server.https ? 'https' : 'http'
        const host = ['::', '::1', '0.0.0.0', '127.0.0.1'].includes(address.address)
          ? 'localhost'
          : address.address

        writeFileSync(HOT_FILE, `${protocol}://${host}:${address.port}`)
      })

      server.httpServer?.once('close', remove)

      // 'exit' só aceita trabalho síncrono; rmSync atende.
      process.once('exit', remove)

      // Registrar um handler para SIGINT/SIGTERM CANCELA o comportamento padrão
      // do Node (encerrar o processo). Sem o process.exit() explícito abaixo,
      // Ctrl+C deixaria de derrubar o dev server.
      for (const signal of ['SIGINT', 'SIGTERM', 'SIGHUP']) {
        process.once(signal, () => {
          remove()
          process.exit(signal === 'SIGINT' ? 130 : 143)
        })
      }
    },
  }
}

export default defineConfig({
  // Raiz do projeto: é isso que faz as chaves do manifest serem
  // 'resources/js/app.js', o mesmo caminho que Config/vite.config.php lista.
  root: projectRoot,

  // OBRIGATÓRIO. O padrão é <root>/public, e o Vite copia esse diretório inteiro
  // para dentro do outDir a cada build — todo upload de public/assets seria
  // duplicado em public/build a cada `neof build`.
  publicDir: false,

  // Sem index.html na raiz e sem fallback de SPA: quem serve HTML é o PHP.
  appType: 'custom',

  plugins: [
    tailwindcss(),
    neoframeworkHot(),
  ],

  build: {
    outDir: `public/${BUILD_DIR}`,
    emptyOutDir: true,

    // String em vez de true: com true o arquivo sai em
    // public/build/.vite/manifest.json, dentro de um diretório iniciado por
    // ponto. O nome explícito evita depender de como o servidor trata dotdirs.
    manifest: 'manifest.json',

    rollupOptions: {
      input: INPUT,
    },
  },

  server: {
    // A página vem de APP_URL e os módulos de outra porta: todo
    // <script type="module"> é uma requisição cross-origin, e o CORS do dev
    // server é restritivo por padrão.
    cors: {
      origin: [
        /^https?:\/\/(?:(?:[^:]+\.)?localhost|127\.0\.0\.1|\[::1\])(?::\d+)?$/,
        ...(process.env.APP_URL ? [process.env.APP_URL.replace(/\/+$/, '')] : []),
      ],
    },

    // Com root na raiz do projeto o dev server enxerga o projeto inteiro.
    // Estes caminhos nunca devem sair pela porta 5173.
    fs: {
      strict: true,
      deny: [
        '.env', '.env.*', '*.{crt,pem}', '**/.git/**',
        'App/**', 'Config/**', 'Cache/**', 'Logs/**',
        'vendor/**', 'public/assets/**',
      ],
    },

    // Descomente ao acessar a aplicação por um hostname que não seja localhost.
    // allowedHosts: ['app.test'],

    // Descomente ao rodar o dev server dentro de um container.
    // host: true,
    // hmr: { host: 'localhost' },
  },
})
