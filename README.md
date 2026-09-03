# NeoFramework

NeoFramework is a modern and robust PHP framework that offers a complete structure for web application development. It provides a clean and organized architecture with advanced features for routing, validation, caching, and much more.

## Main Features

- 🚀 Advanced Routing System with Attribute Support
- 🔒 Integrated Security System
- 📧 Email Management
- 📝 Template System
- 💾 Cache and File Storage
- 🧑‍💼 Jobs Queues
- 📋 Data Validation
- 🔐 Session Management
- 📊 Logging System
- ⚡ Vite Integration (HMR in development, content-hashed assets in production)
- 🔄 Dependency Injection Container

## Requirements

- PHP 8.0 or higher
- Composer
- Web server (Apache/Nginx)
- Node.js 20.19+ or 22.12+, and npm (or pnpm/yarn/bun) — required to build assets

## Installation

1. Clone the repository:
```bash
composer create-project neoframework/neoframework your-project-name
```

2. Install dependencies:
```bash
composer install
npm install
```

3. Configure your environment:
- Copy the `.env.example` file to `.env`
- Adjust settings as needed
```bash
cp .env.example .env
```

## Project Structure

```
your-project/
├── App/
│   ├── Commands/      # Application cli commands
│   ├── Controllers/   # Application controllers
│   ├── Models/        # Data models
│   ├── View/          # View templates
│   ├── Services/      # Business logic services
│   ├── Middleware/    # Request/Response middleware
│   ├── Helpers/       # Helper functions
│   └── Enums/         # Enumeration classes
├── Config/            # Configuration files
├── Logs/             # Application logs
├── resources/        # Frontend sources (Vite entrypoints)
│   ├── css/
│   └── js/
├── Tests/            # Tests Repository
├── Cache/            # Cache files
├── public/           # Public directory (web root)
│   └── build/        # Vite output (generated, git-ignored)
├── vendor/           # Composer dependencies
├── node_modules/     # npm dependencies (git-ignored)
├── package.json
└── vite.config.js
```

## Basic Usage

### Routing with Attributes

```php
use NeoFramework\Core\Abstract\Controller;
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Attributes\RoutePrefix;
use NeoFramework\Core\Response;

#[RoutePrefix('/users')]
class UserController extends Controller
{
    #[Route('/', ['GET'], name: 'users.index')]
    public function index(): Response
    {
        return $this->response;
    }

    #[Route('/{id:\\d+}', ['GET'], name: 'users.show')]
    public function show(int $id): Response
    {
        return $this->json(['id' => $id]);
    }
}
```

Generate links with `route('users.show', ['id' => 10])`. Route paths are absolute;
`{name}` captures a segment, `{id:\\d+}` constrains it, and `{slug?}` is optional.

### Middleware System

#### Middleware Class
```php
final class Auth implements MiddlewareInterface
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        if (!$request->getAttribute('user')) {
            return (new Response())->json(['error' => 'Unauthorized'], 401);
        }
        return $handler->handle($request)->withHeader('X-Authenticated', '1');
    }
}
```

#### Controller
```php
use NeoFramework\Core\Attributes\Middleware;
use NeoFramework\Core\Attributes\Route;

#[Middleware(Auth::class)]
class UserController extends Controller
{
    #[Route('/users', ['GET'])]
    public function index()
    {
        // Controller logic
    }

    #[Route('/users/{id:\\d+}', ['GET'])]
    public function show(int $id)
    {
        // Controller logic
    }
}
```

### Request and Response

Both are PSR-7 messages: `Request` extends `ServerRequestInterface` and `Response`
extends `ResponseInterface`, so any PSR-15 middleware from the ecosystem works
unchanged. On top of the standard API they add NeoFramework conveniences.

**Immutability is the rule that bites first.** Status and headers are immutable —
you must keep the return value. The body is not: `addContent()` mutates it.

```php
// wrong: the return value is discarded, the response stays 200
$this->response->withStatus(201);

// right
return $this->response->withStatus(201)->withHeader('X-Id', '10');
```

#### Reading the request

```php
public function show(int $id): Response
{
    $this->request->get('page');          // query string
    $this->request->post('email');        // parsed body
    $this->request->cookie('session');    // cookie
    $this->request->all();                // query < body < JSON < files
    $this->request->file('avatar');       // UploadedFileInterface|array|null
    $this->request->headerLine('Accept'); // ?string, null when absent
    $this->request->bodyString();         // raw body as string
    $this->request->getBodyAsJson(true);  // decoded JSON
    $this->request->basePath();           // '' unless installed in a subdirectory

    // PSR-7 proper
    $this->request->getMethod();
    $this->request->getUri()->getPath();
    $this->request->getQueryParams();
    $this->request->getHeader('Accept');  // array, per PSR-7
}
```

Pass `true` to `get()`, `post()` and `cookie()` to HTML-escape the value on read.
Input is **not** escaped by default.

#### Building the response

```php
$this->json(['id' => 1]);            // application/json
$this->text('plain');                // text/plain
$this->html($layout);                // text/html, accepts a Layout
$this->response->go('/users');       // internal redirect, 302
$this->response->goToSite('https://example.com');
$this->response->withContentType('text/csv', 'UTF-8');
$this->response->withCookie('token', $value, httpOnly: true, sameSite: 'Lax');
$this->response->addContent('chunk'); // mutates the body, chainable
```

`go()` refuses absolute URLs and `goToSite()` refuses anything that is not
http/https, so a user-supplied destination cannot turn into an open redirect.

An action must return a `ResponseInterface`. Returning `$this->response`
unchanged sends an empty 200.

### Data Validation

```php
use NeoFramework\Core\Validator;
use Respect\Validation\Validator as v;
use NeoFramework\Core\Message;

$validator = new Validator();

$data = [
    'email' => "test@test.com"
    'phone' => "48554115467"
]

$rules = [
    'email' => v::allOf(v::email(), v::uniqueDb(new User, "email")),
    'phone' => v::allOf(v::phone())
]

$messages = [
            'email' => "Email invalid",
            'phone' =>  "Phone invalid",
        ];

$validator->make($this->getArrayData(), $rules, $messages);

if ($validator->hasError()) {
    //set flash message
    Message::setError(...$validator->getErrors());
}
```

### Testing HTTP

`HttpKernel::handle()` returns a response without emitting anything, so tests exercise
the real production stack in memory — no server, no superglobals, no output buffering.

```php
use NeoFramework\Core\Testing\HttpTestCase;

final class UserTest extends HttpTestCase
{
    protected function controllers(): array { return [UserController::class]; }

    public function testShow(): void
    {
        $this->getJson('/users/42')->assertOk()->assertJsonPath('id', 42);
        $this->delete('/users/1')->assertMethodNotAllowed()->assertAllows(['GET', 'HEAD']);
    }
}
```

The client keeps a cookie jar, so session flows are testable, and two clients in the
same process stay independent. `withBasePath()`, `withHeader()` and `withCsrfToken()`
configure it. See `UPGRADE.md` §26.

## Dependency Injection in NeoFramework

NeoFramework uses [PHP-DI](https://php-di.org/) to handle dependency injection, providing an elegant way to manage class dependencies and promote cleaner, more testable code.

### Automatic Constructor Injection

The framework automatically resolves and injects dependencies declared in your class constructors:

```php
use NeoFramework\Core\Attributes\Route;
use NeoFramework\Core\Attributes\Middleware;
use App\Models\User;

class UserController
{
    public function __construct(private User $user)
    {
        // The User model is automatically injected
    }
    
    #[Route('/users', ['GET', 'POST'])]
    #[Middleware(Auth::class)]
    public function index()
    {
        $this->user->get(1);
        // Controller logic here
    }
    
    #[Route('/users/{id:\\d+}', ['GET'])]
    public function show(int $id)
    {
        // Controller logic here
    }
}
```

### Using PHP-DI Attributes

NeoFramework leverages PHP 8's attribute system combined with PHP-DI's attribute support for more flexible dependency injection:

```php
use DI\Attribute\Inject;

class Example
{
    /**
     * Inject dependency based on property type
     */
    #[Inject]
    private Foo $property1;
    
    /**
     * Inject a named dependency
     */
    #[Inject('db.host')]
    private $property2;
    
    /**
     * Alternative named parameter syntax
     */
    #[Inject(name: 'db.host')]
    private $property3;
    
    /**
     * Combined constructor and attribute injection
     */
    public function __construct(Foo $foo, #[Inject('db.host')] $dbHost)
    {
        // $foo is resolved by type
        // $dbHost is injected from the 'db.host' container entry
    }
    
    /**
     * Method injection using type hints
     */
    #[Inject]
    public function method1(Foo $param)
    {
        // $param is automatically injected
    }
    
    /**
     * Method injection with named parameters
     * Note: #[Inject] must be placed on the method too
     */
    #[Inject]
    public function method2(#[Inject('db.host')] $param)
    {
        // $param receives the 'db.host' value
    }
    
    /**
     * Multiple parameter injection using an array
     */
    #[Inject(['db.host', 'db.name'])]
    public function method3($param1, $param2)
    {
        // $param1 receives 'db.host'
        // $param2 receives 'db.name'
    }
    
    /**
     * Mixed injection with named parameters and type hints
     */
    #[Inject(['param2' => 'db.host'])]
    public function method4(Foo $param1, $param2)
    {
        // $param1 is resolved by type
        // $param2 receives 'db.host'
    }
}
```

## Benefits

- **Simplifies code** by removing manual object instantiation
- **Improves testability** through easier dependency mocking
- **Enhances maintainability** by reducing tight coupling between components
- **Supports autowiring** for automatic resolution based on type hints

For more information, visit the [PHP-DI documentation](https://php-di.org/doc/understanding-di.html).

### Cache

```php
class Company extends model
{
    public function get($value = "", string $column = "id", int $limit = 1, bool $cache = true): array|object
    {
        if ($cache === true && $value == 1 && $column == "id") {
            return Cache::get("company_1", function (ItemInterface $item) use ($value, $column, $limit) {
                $item->expiresAfter(3600);
                $item->tag('company');
                return parent::get($value, $column, $limit);
            });
        }

        return parent::get($value, $column, $limit);
    }

    public function set(): self|null
    {
        //logic 

        if ($this->store()) {
            Message::setSuccess("Successfully saved");
            Cache::delete("company_1");
            return $this;
        }

        return null;
    }
}
```

### Templates

```php
namespace App\View\Layout;

use App\Helpers\Functions;
use NeoFramework\Core\Abstract\Layout;
use NeoFramework\Core\Message as CoreMessage;

class Message extends Layout
{
    public function __construct()
    {
        $this->setTemplate("Message.html");
        
        $Messages = [];

        $Messages[] = CoreMessage::getError();
        $Messages[] = CoreMessage::getSuccess();
        $Messages[] = CoreMessage::getMessage();

        $i = 0;

        foreach ($Messages as $Message){
            foreach ($Message as $text){
                if($text){
                    if ($i == 0){
                        $this->tpl->alert = "#f8d7da";
                    }elseif ($i == 1){
                        $this->tpl->alert = "#d1e7dd";
                    }else{
                        $this->tpl->alert = "#fff3cd";
                    }   
                    $this->tpl->message = $text;
                    $this->tpl->block("BLOCK_MESSAGE");
                }
            }
            $i++;
        }
    }
}

```
```html
<div id="message">
    <div class="fixed left-0 top-3 w-full z-[1000]">
    <!-- BEGIN BLOCK_MESSAGE -->
        <div id="alert-{id}" class="alert mx-2 alert-dismissible mt-1 flex justify-between items-center alert_back p-4 text-sm text-gray-800 rounded-[10px]" role="alert" style="background-color: {alert};">   
            <div>{message}</div>   
            <button type="button" class="btn-close" data-bs-dismiss="alert" aria-label="Close"></button>
            <button type="button" class="btn-close d-none" onclick="document.querySelector('#alert-{id}').remove()">
                <i class="fa-solid fa-xmark"></i>
            </button>
        </div>
    <!-- END BLOCK_MESSAGE -->
    </div>
</div>
```

### Models

#### Selecting Records

##### Select by ID
```php
// Returns an object with all table columns based on the provided $id
$result = (new Scheduling)->get($id);
```

##### Select by Name
```php
// Returns an object with all table columns based on the provided $name
$result = (new Scheduling)->get($name, "name");
```

##### Select All Records
```php
// Returns an array of objects with all columns and table records
$result = (new Scheduling)->getAll();
```

##### Select with Filters
```php
// Returns an array of objects with all table columns based on the provided filters
$db = new Scheduling;
$results = $db->addFilter("dt_ini", ">=", $dt_start)
              ->addFilter("dt_fim", "<=", $dt_end)
              ->addFilter("id_agenda", "=", intval($id_agenda))
              ->addFilter("status", "!=", $status)
              ->selectAll();
```

##### Select with Joins and Filters
```php
// Returns an array of objects with the specified columns, based on added filters and joins
$db = new Scheduling;
$result = $db->addJoin("LEFT", "user", "user.id", "scheduling.id_user")
             ->addJoin("INNER", "schedule", "schedule.id", "scheduling.id_schedule")
             ->addJoin("LEFT", "client", "client.id", "scheduling.id_client")
             ->addJoin("INNER", "employee", "employee.id", "scheduling.id_employee")
             ->addFilter("schedule.id_company", "=", $id_company)
             ->selectColumns("scheduling.id", "user.cpf_cnpj", "client.name as cli_name", "user.name as user_name", "user.email", "user.phone", "schedule.name as schedule_name", "employee.name as employee_name", "dt_ini", "dt_fim");
```

##### Select with Filters and Limit
```php
// Returns an array of objects with specified columns that match the provided values, based on filters and specified limit
$db = new City;
$result = $db->addFilter("name", "LIKE", "%" . $name . "%")
             ->addLimit(1)
             ->selectByValues(["uf"], [$id_uf], true);
```

##### Insert/Update Records

```php
$values = new Employee;

// If $values->id is null, empty, or 0, it will attempt an INSERT command. Otherwise, it will attempt an UPDATE.
$values->id = null; // or "" or 0
$values->id_user = $id_user;
$values->name = $name;
$values->cpf_cnpj = $cpf_cnpj;
$values->email = $email;
$values->phone = $phone;
$values->hour_ini = $hour_ini;
$values->hour_fim = $hour_fim;
$values->lunch_hour_ini = $lunch_hour_ini;
$values->lunch_hour_fim = $lunch_hour_fim;
$values->days = $days;

// Returns false or the record ID
$return = $values->store();
```

#### Deleting Records

##### Delete by Filter
```php
$db = new Employee;

// Returns true or false
$return = $db->addFilter("name", "=", "Diogo")->deleteByFilter();
```

##### Delete by ID
```php
$id = 1;
$db = new employee;

// Returns true or false
$return = $db->delete($id);
```

#### Using Transactions

```php
    try{   
        connection::beginTransaction();

        if ($schedule->set()){ 

            $scheduleUser = new scheduleUser;
            $scheduleUser->id_user = $user->id;
            $scheduleUser->id_schedule = $schedule->id;
            $scheduleUser->set();

            if($schedule->id_employee){
                $scheduleEmployee = new scheduleEmployee;
                $scheduleEmployee->id_employee = $schedule->id_employee;
                $scheduleEmployee->id_schedule = $schedule->id;
                $scheduleEmployee->set();
            }
            connection::commit();
        }
    }catch (\exception $e){
        connection::rollBack();
    }
```

#### Other Examples

##### Using the DB Class Directly
```php
$id = 1;
$db = new db("tb_employee");

// Returns true or false
$return = $db->delete($id);
```

#### Database Creation/Modification

##### Create a Table

Inside the `App/Models` folder, create a class that describes your table. The directory is
scanned recursively, so `App/Models/Billing/Invoice.php` is `App\Models\Billing\Invoice`.

```php
<?php

namespace App\Models;

use App\Models\Generated\StateTable;
use Diogodg\Neoorm\Abstract\Model;
use Diogodg\Neoorm\Migrations\Col;
use Diogodg\Neoorm\Migrations\Table;

/**
 * The annotation is what gives `State::ref()` its concrete type. It is a comment, not a
 * `use`: a `use` of something under Generated/ would make the model fatal when the
 * directory is missing — and `model:types` has to READ the models to create it.
 *
 * @extends Model<StateTable>
 */
class State extends Model
{
    // Mandatory: the table name in the database.
    public const table = "state";

    // Describes the table. Columns are a map of `name => Col`, so the name is the key
    // and the type is a factory instead of a free-form string.
    //
    // `Col::id()` is an INT primary key with auto increment — the first line of almost
    // every model.
    public static function table(): Table
    {
        return Table::make(self::table, comment: "State table")
            ->columns([
                'id'      => Col::id()->comment("State ID"),
                'name'    => Col::varchar(120)->notNull()->comment("State name"),
                'uf'      => Col::char(2)->notNull()->comment("UF name"),
                'country' => Col::int()->notNull()->references(Country::class)->comment("Country of the state"),
                'ibge'    => Col::int()->unique()->comment("IBGE id of the state"),
                'ddd'     => Col::varchar(50)->comment("DDDs separated by , of the UF"),
            ]);
    }
}
```

Describing a table is an **in-memory** operation: `table()` opens no connection and runs
no DDL.

Column modifiers chain: `notNull() nullable() primary() unique() autoIncrement()
unsigned() index() default($v) defaultRaw($sql) defaultNull() comment($t) collation($c)
references(Other::class)`. What does not fit in a single column goes on the table:
`primary([...])`, `unique($name, [...])`, `index($name, [...])`, `check($expr)`,
`foreignKey($table, [...], [...])` for composite keys, and `timestamps()`.

##### Seed a Table

Initial data lives in `App/Seeders`, one class per table — not inside the model. Schema and
data change for different reasons and at a different pace.

```php
<?php

namespace App\Seeders;

use App\Models\Generated\Inserts\StateInsert;
use App\Models\Generated\Tables;
use App\Models\State;
use Diogodg\Neoorm\Migrations\Seed\Seeder;
use Diogodg\Neoorm\Query\Executor;

final class StateSeeder extends Seeder
{
    public static function table(): string
    {
        return State::table;
    }

    public function run(Executor $db): void
    {
        // Seeders must be idempotent: `db:seed` can run again, and the runner keeps no
        // record of what already ran.
        if ($db->select()->from(Tables::state())->count() > 0) {
            return;
        }

        $db->insert(Tables::state())
            ->values(new StateInsert(name: "Acre", uf: "AC", country: 1, ibge: 12, ddd: "68"))
            ->values(new StateInsert(name: "Alagoas", uf: "AL", country: 1, ibge: 27, ddd: "82"))
            ->execute();
    }
}
```

The executor arrives as a **parameter**, and it is the `Tx` of the transaction `db:seed`
opened: if one seeder fails halfway, no partial data is left behind. The run **order comes
from the foreign key graph**, not from the file name — the `state` seeder runs after the
`country` one because the table depends on it.

##### Query from the model

```php
$s = State::ref();                          // StateTable, typed columns
$db->select()->from($s)->where(eq($s->ibge, 12))->one();
```

After creating all the classes, generate a migration and apply it:

```bash
php neof migration:generate initial   # writes Migrations/<dialect>/0000_initial.sql
php neof migration:up                 # applies it
php neof db:check                     # exits 0 when models, snapshot and DB agree
```

`migration:generate` **never opens a database connection** — it compares your models
against the last committed snapshot and writes SQL you can read in code review before
it touches any environment.

From then on, every model change is one more numbered file:

```bash
php neof migration:generate add_slug
php neof migration:up
```

Commit everything under `Migrations/`: the `.sql` files, `journal.json` and
`meta/*.json` are source code. The snapshot is the differ's only input, so outside
the repository two developers each generate a `0002` with different contents and the
same number.

In development, when you would rather not keep a file per experiment:

```bash
php neof db:push       # converge the database directly, writing no migration
php neof db:reset      # drop, recreate, and apply every migration
php neof db:seed       # populate
```

There are no `down` migrations, deliberately: an automatic `down` suggests a
reversibility that does not exist — a `DROP COLUMN` undone recreates the column
*empty*. In development you use `db:reset`; in production you migrate forward.

## Assets (Vite)

Assets are compiled by [Vite](https://vite.dev). You get module resolution,
tree-shaking, code splitting, content-hashed filenames and Hot Module
Replacement in development.

```
your-project/
├── resources/
│   ├── css/app.css   # CSS entrypoint (imports Tailwind)
│   └── js/app.js     # JS entrypoint
├── Config/
│   └── vite.config.php   # Entrypoints the PHP side injects
└── vite.config.js        # Vite itself: input, output, dev server
```

### The `{neof_vite}` placeholder

Put it in the `<head>` of your layout template. It is the same mechanism as
`{neof_csrf_token}`: the framework fills it in whenever the document declares
it, and does nothing when it does not.

```html
<!DOCTYPE html>
<html lang="en">
<head>
  <meta charset="utf-8">
  <title>{TITULO}</title>
  {neof_vite}
</head>
<body>
  {CONTEUDO}
</body>
</html>
```

The placeholder is **case-sensitive**, and it expands to different markup
depending on the mode:

- **Development** — a `<script>` for the Vite client plus one tag per
  entrypoint, all pointing at the dev server, with HMR.
- **Production** — a `<link rel="stylesheet">` for each stylesheet, a
  `<link rel="modulepreload">` for each imported chunk, and a
  `<script type="module">` for each entrypoint, all with content-hashed names.

Declare it once per document. A layout that also injects `{neof_vite}` into a
sub-template would load the same modules twice.

### Development

```bash
./vendor/bin/neof vite:dev     # or: npm run dev
```

This starts the dev server and writes a `hot` file at the project root, which is
how PHP knows to point at it. Stopping the server removes the file.

### Production

```bash
./vendor/bin/neof build        # or: npm run build
```

Output goes to `public/build/`. The command exits non-zero when the build fails,
so `neof build && deploy` is safe.

### Multiple entrypoints

Add the entrypoint to **both** `vite.config.js` (`build.rollupOptions.input`)
and `Config/vite.config.php` (`entrypoints`), then declare it on the layout of
that area:

```php
namespace App\View\Layout;

use NeoFramework\Core\Abstract\Layout;

class Admin extends Layout
{
    protected array $viteEntrypoints = ['resources/css/admin.css', 'resources/js/admin.js'];

    public function __construct()
    {
        $this->setTemplate('admin.html');
    }
}
```

A layout that declares nothing uses the list from `Config/vite.config.php`.

### Tailwind

Tailwind v4 ships enabled, through the `@tailwindcss/vite` plugin. Its entry is
the `@import "tailwindcss";` at the top of `resources/css/app.css`. There is no
separate build step and no standalone binary.

### Deploy

Run `npm ci && ./vendor/bin/neof build` in CI and publish `public/build/`, or
commit the directory. Also make sure that `ENVIRONMENT=prod` and that no `hot`
file is shipped — although the framework ignores it under `prod` anyway.

If the application runs from a subdirectory, set `APP_URL`: without it, asset
URLs resolve against the domain root and 404.

### Troubleshooting

| Symptom | Cause and fix |
|---|---|
| `Manifest do Vite não encontrado` | Assets were never built. Run `neof build`. |
| `Entrada [...] não existe no manifest` | The entrypoint is missing from `build.rollupOptions.input` in `vite.config.js`, or the two config files disagree on the path. |
| HMR does not connect | Check the browser console for a CSP violation, and `server.cors` in `vite.config.js`. |
| Page points at `localhost:5173` in another environment | A stale `hot` file. Delete it (`rm hot`). |
| Assets 404 under a subdirectory | Set `APP_URL` in `.env`. |
| Browser blocks the dev server as mixed content | The page is `https` and the dev server is `http`. Use the same scheme, or set `server.https` in `vite.config.js`. |

## NeoFramework CLI Commands

The NeoFramework uses [adhocore/php-cli](https://github.com/adhocore/php-cli) to handle command-line operations in a structured and developer-friendly way.

### Overview

NeoFramework CLI commands provide a standardized approach to performing common development tasks, such as database migrations, code generation, and application management. Each command is designed to be intuitive and follows a consistent pattern for ease of use.

### Creating Commands

Commands in NeoFramework extend the `Ahc\Cli\Input\Command` class from the adhocore/php-cli library. Here's how to create a custom command:

```php
<?php 
namespace App\Commands;

use Ahc\Cli\Input\Command;
use Ahc\Cli\Output\Color;

class YourCommand extends Command
{
    //alias for yout command
    const ALIAS = "yc";

    public function __construct()
    {   
        // Define command name and description
        parent::__construct("command-name", "Description of what your command does");
        
        // Set version and add command options
        $this->version("1.0")
             ->option("-s --some-option", "Description of this option");
    }

    public function execute($someOption)
    {
        $color = new Color;
        
        try {
            // Your command logic here
            echo $color->green("Command executed successfully!");
        }
        catch(\Exception $e) {
            echo $color->error($e->getMessage() . PHP_EOL . $e->getTraceAsString());
        }
    }
}
```

### Built-in commands

The migration commands ship with the framework — you do not write them. They are
split by what they touch: `migration:*` changes files in your repository, `db:*`
changes the live database.

| Command | Alias | What it does |
|---|---|---|
| `migration:generate [name]` | `mg` | writes a migration. Opens no connection |
| `migration:up` | `mu` | applies what is pending |
| `migration:status` | `ms` | shows applied, pending and inconsistent migrations |
| `db:push` | `dp` | converges the database directly, no file (development) |
| `db:pull` | `dl` | reads the database into a snapshot file |
| `db:check` | `dc` | detects drift in three axes. **The CI gate** |
| `db:seed` | `ds` | populates the database |
| `db:reset` | `dr` | drops, recreates, applies everything (development) |
| `model:phpdoc` | `mp` | rewrites the models' `@property` docblocks |

Exit codes are a contract: **0** success, **1** failure or drift, **2** nothing was
done because a decision is missing from you (an ambiguous rename, a deletion to
confirm).

### Usage

To use CLI commands in your NeoFramework application:

1. Run commands from your project root directory
2. Use the following syntax:

```bash
php neof command-name [options]
```

### Examples:

```bash
# Write a migration from your models
php neof migration:generate add_slug

# Apply pending migrations
php neof migration:up

# Wipe and rebuild the development database, then seed it
php neof db:reset --seed

# Fail the build if models, snapshot and database disagree
php neof db:check

# Show help for a command
php neof migration:up -h

# Start the Vite dev server with HMR
php neof vite:dev

# Compile the assets for production
php neof build

# List all available commands
php neof
```

### Command Features

- **Automatic Help Generation**: Each command comes with automatically generated help documentation
- **Option Handling**: Short (-x) and long (--option) option formats are supported
- **Colorized Output**: Use the Color class to make output more readable
- **Error Handling**: Structured exception handling with helpful error messages
- **Environment Awareness**: Commands can behave differently based on the environment (dev, prod, etc.)

### Adding Your Commands

Place your custom commands in the `App\Commands` namespace to have them automatically discovered by the framework.

### Further Documentation

For more details on the underlying CLI library capabilities, refer to the [adhocore/php-cli documentation](https://github.com/adhocore/php-cli).

## Jobs Queue System

The NeoFramework provides a robust job queue system that allows you to process tasks asynchronously. The system supports multiple queue drivers and includes features like job retries, locking, and failure handling.

### Features

- Multiple queue drivers (Redis, Files)
- Job retry mechanism with configurable attempts
- Job locking to prevent duplicate processing
- Automatic failure handling
- Queue prioritization
- Background processing

### Configuration

Set the queue driver in your environment file:

```env
QUEUE_DRIVER=redis  # or 'files'
```

### Usage

1. Create a job class:

```php
use NeoFramework\Core\Abstract\Job;

class ProcessOrderJob extends Job
{
    public function handle()
    {
        // Your job logic here
    }
}
```

2. Dispatch a job:

```php
//dispache a job
ProcessOrderJob::dispatch(array $args = [], ?\DateTime $schedule = null,string $queue = "default")

//dispache with a schedule time
ProcessOrderJob::later(\DateTime $schedule, array $args = [],string $queue = "default")
```

3. Process jobs:

Run this command on terminal

```bash
php neof queue:work
```

### Job Processing

- Jobs are processed in the order they are queued
- Failed jobs are automatically retried (default: 3 attempts)
- Jobs can be locked to prevent duplicate processing
- Failed jobs are marked with error messages for debugging

### Queue Drivers

#### Redis Driver
- Fast and reliable
- Supports multiple workers
- Requires Redis server

#### Files Driver
- Simple file-based storage
- Good for development and testing
- No external dependencies
- 
## Configuration

The framework uses environment variables for configuration. Configure your `.env` file with the following variables:

```env
FIRSTKEY = "key"
SECONDKEY = "sec"
ENVIRONMENT=dev
# Only when the app is served from a subdirectory (https://host/app).
# Leave unset at the domain root; APP_BASE_PATH wins over the SCRIPT_NAME guess.
APP_BASE_PATH=
DRIVER=pgsql
DBHOST=postgres
DBPORT=5432
DBNAME=gamelobby
DBCHARSET=utf8mb4
DBUSER=postgres
DBPASSWORD=postgres
PATH_MODEL=./App/Models
MODEL_NAMESPACE=App\Models
SMTP_SERVIDOR=""
SMTP_PORT=""
SMTP_USUARIO=""
SMTP_SENHA=""
SMTP_ENCRYPTION=""
SMTP_EMAIL=""
SMTP_NOME=""
AWS_VERSION=latest
AWS_REGION=us-west-2
AWS_BUCKETNAME=bucket1
```

## Security

- Protection against SQL Injection
- Protection against CSRF
- Protection against XSS
- Data validation
- Secure session management
- Encryption of sensitive data

## License

This project is licensed under the MIT License - see the [LICENSE](LICENSE) file for details.
