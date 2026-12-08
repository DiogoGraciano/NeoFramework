# Segurança

O NeoFramework aplica proteções essenciais no pipeline HTTP por padrão, sem exigir configuração manual extensa para o caso comum.

## Proteção contra CSRF

O middleware `NeoFramework\Core\Middleware\Csrf` protege automaticamente rotas de escrita (`POST`, `PUT`, `PATCH`, `DELETE`). Métodos seguros (`GET`, `HEAD`, `OPTIONS`, `TRACE`) passam sem exigir token.

O token é gerado por sessão (`Session::getCsrfToken()`) e validado em tempo constante (`hash_equals`). Ele pode ser enviado de duas formas:

1. **Formulários HTML:** adicione o placeholder `{neof_csrf_token}` dentro da tag `<form>` (o `Layout` injeta um `<input type="hidden" name="CSRF_TOKEN" value="...">`).
2. **Requisições AJAX/Fetch:** envie o header `X-CSRF-TOKEN`.

### Desativando CSRF em rotas de API stateless

Em APIs autenticadas por token no header (`Authorization: Bearer ...`) que **não** aceitam autenticação por cookie de sessão, desative o CSRF na rota ou no controller:

```php
// Em uma rota específica:
#[Route('/api/orders', ['POST'], validCsrf: false)]
public function store(CreateOrder $input): Response {}

// Em todo o controller:
final class ApiOrderController extends Controller
{
    public const skipCsrfValidation = true;
}
```

> [!WARNING]
> Nunca desative CSRF em rotas que autenticam usuários via cookie de sessão (`SessionGuard`).

## CORS

Configure o CORS em `Config/cors.php` (desabilitado por padrão):

```php
// Config/cors.php
return [
    'enabled' => (bool) env('CORS_ENABLED', false),
    'allowed_origins' => ['https://app.exemplo.com'],
    'allowed_methods' => ['GET', 'POST', 'PUT', 'DELETE', 'OPTIONS', 'PATCH'],
    'allowed_headers' => ['Content-Type', 'Authorization', 'X-Requested-With', 'Accept', 'Origin'],
    'exposed_headers' => [],
    'max_age' => 86400,
    'allow_credentials' => false,
];
```

O middleware `Cors` responde preflights `OPTIONS` automaticamente com `204` e recusa na inicialização a combinação insegura `allow_credentials: true` com `allowed_origins: ['*']`.

## Headers de segurança e CSP

O middleware `SecurityHeaders` (controlado por `Config/security_headers.php`, habilitado por padrão) aplica headers de endurecimento em todas as respostas:

| Header | Valor padrão |
|---|---|
| `X-Frame-Options` | `SAMEORIGIN` |
| `X-Content-Type-Options` | `nosniff` |
| `Referrer-Policy` | `strict-origin-when-cross-origin` |
| `Permissions-Policy` | `geolocation=(),microphone=(),camera=()` |
| `Strict-Transport-Security` | `max-age=31536000; includeSubDomains` (somente em HTTPS) |
| `Content-Security-Policy` | Política restritiva baseada em `'self'` sem `'unsafe-inline'` nem `'unsafe-eval'` |

Em desenvolvimento, `vite_csp_relax => true` libera a origem do Vite dev server para o HMR funcionar sem enfraquecer a política de produção (`ENVIRONMENT=prod` nunca relaxa a CSP).

## Proxies e hosts confiáveis

Atrás de Nginx, Traefik, Cloudflare ou Load Balancer, declare explicitamente quais proxies e hosts são confiáveis em `Config/http.php`:

```php
// Config/http.php
return [
    'base_path' => env('APP_BASE_PATH'),
    'trusted_proxies' => ['10.0.0.1', '172.16.0.0/12'],
    'trusted_hosts' => ['app.exemplo.com', '*.app.exemplo.com'],
];
```

Isso impede spoofing de `X-Forwarded-For`, `X-Forwarded-Proto` e ataques de Host Header Injection (especialmente importante ao usar `#[RouteHost]`).

## Criptografia autenticada (`Criptrografy`)

`NeoFramework\Core\Criptrografy` cifra dados sensíveis usando **AES-256-CBC** com **Encrypt-then-MAC (`HMAC-SHA3-512`)** e codificação Base64 URL-safe. O HMAC é verificado em tempo constante antes da descriptografia, prevenindo ataques de padding oracle.

Configure duas chaves distintas e aleatórias em `.env` (lidas por `Config/crypto.php`):

```bash
# Gere chaves de 32 bytes em base64
openssl rand -base64 32
```

```dotenv
FIRSTKEY="base64-chave-de-criptografia"
SECONDKEY="base64-chave-de-autenticacao-hmac"
```

```php
use NeoFramework\Core\Criptrografy;

$cipher = Criptrografy::encrypt('dado-confidencial');
$plain  = Criptrografy::decrypt($cipher); // 'dado-confidencial' ou null se adulterado
```

> [!NOTE]
> `crypto.authentication_key` (`SECONDKEY`) também é usada para assinar [URLs assinadas](/reference/routing#urls-assinadas) via `signed_route()`.

## Hashing de senhas (`PasswordHasher`)

Use `NeoFramework\Core\Auth\PasswordHasher` (wrapper sobre `password_hash` / `password_verify` / `password_needs_rehash`) em vez de criar hashes manuais:

```php
use NeoFramework\Core\Auth\PasswordHasher;

$hasher = new PasswordHasher();
$hash = $hasher->hash($plainPassword);

if ($hasher->verify($plainPassword, $hash)) {
    if ($hasher->needsRehash($hash)) {
        $newHash = $hasher->hash($plainPassword);
        // atualize o hash persistido
    }
}
```

Para autenticação, políticas de autorização, proteção contra força bruta e rate limiting, consulte [Autenticação e autorização](/reference/auth) e [Rate limiting](/reference/rate-limiting).
