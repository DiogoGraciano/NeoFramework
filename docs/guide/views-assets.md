# Views, templates e Vite

O sistema de templates mantém o HTML fora dos controllers. Layouts organizam a moldura da página, templates declaram a marcação e o [Vite](https://vite.dev) compila CSS (com Tailwind v4 no skeleton) e JavaScript com HMR em desenvolvimento e arquivos com hash de conteúdo em produção.

## Layout e template

Um layout herda de `NeoFramework\Core\Abstract\Layout` e carrega um arquivo em `App/View/Templates/`:

```php
<?php
declare(strict_types=1);

namespace App\View\Layout;

use NeoFramework\Core\Abstract\Layout;

final class Main extends Layout
{
    public function __construct(string $title = 'NeoFramework', string $content = '')
    {
        $this->setTemplate('main.html');
        $this->tpl->TITLE = $title;
        $this->tpl->CONTENT = $content;
    }
}
```

```html
<!-- App/View/Templates/main.html -->
<!DOCTYPE html>
<html lang="pt-BR">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>{TITLE}</title>
  {neof_vite}
</head>
<body>
  <main>{!CONTENT}</main>
</body>
</html>
```

No controller, devolva o layout diretamente com `$this->html(new Main(...))`.

### Blocos repetíveis

Blocos HTML delimitados por comentários permitem renderizar listas ou trechos condicionais:

```html
<ul>
  <!-- BEGIN BLOCK_ITEM -->
  <li>{ITEM_NAME}</li>
  <!-- END BLOCK_ITEM -->
</ul>
```

```php
foreach ($items as $item) {
    $this->tpl->ITEM_NAME = $item->name;
    $this->tpl->block('BLOCK_ITEM');
}
```

## Auto-escaping de HTML

O motor de templates suporta auto-escaping configurável em `Config/template.php` (habilitado por padrão no skeleton):

```php
// Config/template.php
<?php
declare(strict_types=1);

return [
    'cache' => env('TEMPLATE_CACHE', true),
    'auto_escape' => env('TEMPLATE_AUTO_ESCAPE', true),
];
```

Com `template.auto_escape = true`, toda interpolação (`{VAR}`, `{OBJ->prop}`, `{VAR|modifier}`) passa automaticamente por `htmlspecialchars(..., ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8')`.

Para inserir HTML confiável explicitamente sem escape:

- **No template:** use `{!VAR}`, `{!OBJ->prop}` ou o modifier `{VAR|raw}`.
- **No PHP:** atribua `NeoFramework\Core\Template\RawHtml::of($html)` ou chame `$this->tpl->setRaw('CONTENT', $html)`.
- **Escape explícito:** `{VAR|e}` (ou `{VAR|escape}`) escapa mesmo com `auto_escape` desligado e não gera escape duplo quando está ligado.

Os placeholders internos gerenciados pelo `Layout` (`{neof_csrf_token}` e `{neof_vite}`) já utilizam `RawHtml`, mantendo as tags HTML intactas com `auto_escape` ativado.

> [!NOTE]
> Em aplicações sem `Config/template.php`, o default interno de `template.auto_escape` é `false` por retrocompatibilidade. Em projetos novos, mantenha `auto_escape => true`.

## Integração com Vite

### Configuração

`Config/vite.config.php` declara os entrypoints que `{neof_vite}` injeta no `<head>`. Eles devem coincidir com `build.rollupOptions.input` em `vite.config.js`:

```php
// Config/vite.config.php
return [
    'entrypoints' => [
        'resources/css/app.css',
        'resources/js/app.js',
    ],
    'build_path' => 'build',
    'hot_file' => 'hot',
];
```

E em `Config/vite.php` você controla a ativação do Vite em produção:

```php
// Config/vite.php
return [
    'enabled_in_production' => (bool) env('VITE_ENABLED_IN_PRODUCTION', false),
];
```

### Placeholder `{neof_vite}`

Coloque `{neof_vite}` (case-sensitive) uma única vez no `<head>` do layout principal:

- **Desenvolvimento:** injeta o cliente HMR do Vite e cada entrypoint apontando para o dev server (lido do arquivo `hot`).
- **Produção:** injeta `<link rel="stylesheet">`, `<link rel="modulepreload">` e `<script type="module">` usando o `public/build/manifest.json` com nomes com hash de conteúdo.

### Múltiplos entrypoints por área

Para carregar um bundle específico em uma seção (ex.: painel administrativo), adicione o arquivo em `vite.config.js` e `Config/vite.config.php`, e declare `$viteEntrypoints` no layout daquela área:

```php
final class AdminLayout extends Layout
{
    protected array $viteEntrypoints = [
        'resources/css/admin.css',
        'resources/js/admin.js',
    ];

    public function __construct()
    {
        $this->setTemplate('admin.html');
    }
}
```

### Comandos de desenvolvimento e build

```bash
# Instalar dependências front-end (Vite + Tailwind v4 no skeleton)
npm install

# Subir dev server com HMR (ou: npm run dev)
php neof vite:dev

# Compilar assets em public/build/ para produção (ou: npm run build)
php neof build
```

`php neof build` retorna código diferente de zero em caso de falha, permitindo encadear `php neof build && ./deploy.sh` com segurança.

### Diagnóstico rápido

| Sintoma | Causa provável e solução |
|---|---|
| `Manifest do Vite não encontrado` | Os assets ainda não foram compilados. Execute `php neof build`. |
| `Entrada [...] não existe no manifest` | Divergência entre `build.rollupOptions.input` (`vite.config.js`) e `Config/vite.config.php`. |
| HMR bloqueado no navegador | Verifique o CSP no console (`VITE_CSP_RELAX=true` em dev) e `server.cors` em `vite.config.js`. |
| Página aponta para `localhost:5173` em staging | Arquivo `hot` residual na raiz. Remova-o (`rm hot`); em `ENVIRONMENT=prod` ele é ignorado. |
| Assets retornam 404 em subdiretório | Defina `APP_URL` no `.env` com o prefixo do subdiretório. |
