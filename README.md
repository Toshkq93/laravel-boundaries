# Laravel Boundaries

[![tests](https://github.com/toshkq93/laravel-boundaries/actions/workflows/tests.yml/badge.svg)](https://github.com/toshkq93/laravel-boundaries/actions/workflows/tests.yml)
[![Latest Version](https://img.shields.io/packagist/v/toshkq93/laravel-boundaries.svg)](https://packagist.org/packages/toshkq93/laravel-boundaries)
[![License](https://img.shields.io/packagist/l/toshkq93/laravel-boundaries.svg)](LICENSE)

A modular monolith for Laravel whose module boundaries are declared and checked.

Splitting an application into `modules/Billing`, `modules/Catalog` and so on is easy. Keeping `Billing` from reaching into the internals of `Catalog` a year later is not: nothing in Laravel stops it. This package gives every module its own service provider, a list of the modules it may use (`$dependsOn`) and a public API (`Contracts/`, `Events/`, `Data/`). `modules:check` reads your code and fails CI when a module uses another module's internals, a module it did not declare, exposes its own internals in its public API, or when dependencies form a cycle. `modules:graph` shows how the modules are connected.

## Requirements

- PHP 8.2+
- Laravel 11, 12 or 13

## Installation

```bash
composer require toshkq93/laravel-boundaries
```

The service provider is auto-discovered. Optionally publish the config and the stubs:

```bash
php artisan vendor:publish --tag=boundaries-config
php artisan vendor:publish --tag=boundaries-stubs
```

## Quick start

```bash
php artisan make:module Billing
```

```
modules/Billing/
├── Providers/BillingServiceProvider.php   Modules\Billing\Providers\BillingServiceProvider
├── Contracts/                             public API: interfaces other modules depend on
├── Events/                                public API: events other modules listen to
├── Data/                                  public API: DTOs passed between modules
├── config/billing.php                     config('billing.*')
├── database/migrations/
├── lang/                                  __('billing::messages.paid')
└── routes/
    ├── api.php                            "api" middleware group, /api prefix
    └── web.php                            "web" middleware group
```

The first `make:module` adds the PSR-4 entry to `composer.json` and runs `composer dump-autoload`:

```json
"autoload": {
    "psr-4": {
        "App\\": "app/",
        "Modules\\": "modules/"
    }
}
```

Only that line is added; the rest of the file keeps its formatting. Later modules need neither the entry nor a dump. If `composer.json` already maps `Modules\` to another directory, the command leaves it alone and tells you what to change.

The module's provider is registered automatically, so the module's routes, config, migrations and translations work right away:

```bash
php artisan modules:list
```

```
+----------+------------------+------------------+-------------------------+------------------------------+
| Module   | Namespace        | Path             | Provider                | Depends on                   |
+----------+------------------+------------------+-------------------------+------------------------------+
| Billing  | Modules\Billing  | modules/Billing  | BillingServiceProvider  | Catalog                      |
| Catalog  | Modules\Catalog  | modules/Catalog  | CatalogServiceProvider  | —                            |
| Shipping | Modules\Shipping | modules/Shipping | ShippingServiceProvider | Billing, Warehouse (missing) |
+----------+------------------+------------------+-------------------------+------------------------------+
```

`modules:list --json` prints the same as JSON (with `missing_dependencies` per module) for scripts and CI.

`make:module` refuses to touch an existing module. `--force` overwrites the generated files (provider, routes, config) with fresh stubs; the module's other files stay.

## The module service provider

```php
namespace Modules\Billing\Providers;

use Toshkq93\Boundaries\ModuleServiceProvider;

class BillingServiceProvider extends ModuleServiceProvider
{
    /**
     * Modules Billing uses, by name.
     *
     * @var list<string>
     */
    protected array $dependsOn = ['Catalog'];

    public array $bindings = [
        PaymentGateway::class => StripeGateway::class,
    ];

    public function register(): void
    {
        parent::register();

        //
    }

    public function boot(): void
    {
        parent::boot();

        //
    }
}
```

Keep the `parent::register()` and `parent::boot()` calls: they load what the module ships, by convention, from the module root:

| What | Where | How it is loaded |
|------|-------|------------------|
| Config | `config/billing.php` | merged as `billing`: `config('billing.currency')` |
| | `config/gateways.php` (any other file) | merged as `billing.gateways`: `config('billing.gateways.default')` |
| Web routes | `routes/web.php` | `web` middleware group |
| API routes | `routes/api.php` | `api` middleware group, `/api` prefix |
| Migrations | `database/migrations` | `php artisan migrate` runs them |
| Translations | `lang/en/messages.php`, `lang/en.json` | `__('billing::messages.paid')`, JSON strings |

Each part is loaded only when the file or directory exists. Config values the application already set (for example in `config/billing.php` of the app) win over the module's, as with `mergeConfigFrom()`. Routes are skipped when the routes are cached (`route:cache` caches them with the rest).

The alias (`billing`) is the module name in snake case: `OrderHistory` gets `config('order_history.*')` and `__('order_history::…')`.

To change a convention, override the method or property:

```php
protected string $apiPrefix = 'api/v1';            // prefix of routes/api.php

public function moduleAlias(): string              // config key and translation namespace
{
    return 'payments';
}

protected function bootRoutes(): void              // registerConfig(), bootListeners(), bootMigrations(), bootTranslations() too
{
    Route::middleware(['api', 'auth:sanctum'])->prefix('api/billing')->group($this->modulePath('routes/api.php'));
}
```

The module root is the parent of the directory the provider lives in (`modules/Billing` for `modules/Billing/Providers/BillingServiceProvider.php`). A provider kept elsewhere overrides `modulePath()`.

### Dependencies

`$dependsOn` lists the modules this module uses. It decides the registration order, shows in `modules:list`, and is the rule `modules:check` enforces.

### Public API

Other modules may use only the public folders of a module: `Contracts/`, `Events/` and `Data/` (`public` in the config). A module can set its own list, of folders or single classes. It replaces the default one:

```php
protected ?array $public = ['Contracts', 'Events', 'Services/Open', 'Facades/Billing'];
```

## Communication between modules

A module talks to another one in two ways: it calls a contract, or it listens to an event. In both cases the module that knows about the other one names it in `$dependsOn`.

### Contracts

Use a contract when a module needs an answer. `Catalog` publishes an interface and the data it returns, and binds its own implementation with Laravel's `$bindings` (or `$singletons` for a shared instance):

```php
// modules/Catalog/Contracts/ProductCatalog.php
interface ProductCatalog
{
    public function find(int $id): ?ProductData;      // Modules\Catalog\Data\ProductData, not the model
}

// modules/Catalog/Providers/CatalogServiceProvider.php
public array $bindings = [
    ProductCatalog::class => EloquentProductCatalog::class,
];
```

`Billing` declares `$dependsOn = ['Catalog']` and asks for the interface:

```php
class PayForProduct
{
    public function __construct(private readonly ProductCatalog $catalog) {}
}
```

`$bindings` and `$singletons` are plain Laravel: the application registers them together with the provider.

### Events

Use an event when a module only announces what happened. `Billing` publishes and dispatches it, without knowing who listens:

```php
// modules/Billing/Events/InvoicePaid.php
final readonly class InvoicePaid
{
    public function __construct(
        public int $invoiceId,                        // an id or a DTO from Data/, not the Invoice model
        public string $productName,
    ) {}
}
```

The listening module depends on the publisher and lists its listeners in `$listen`:

```php
// modules/Shipping/Providers/ShippingServiceProvider.php
protected array $dependsOn = ['Billing'];

protected array $listen = [
    InvoicePaid::class => [PrepareParcel::class],     // PrepareParcel::handle(InvoicePaid $event)
];
```

Only the classes in `$listen` are registered. Nothing is discovered in `Listeners/`, so the provider shows everything the module reacts to. These are ordinary Laravel events: queued listeners, `Event::fake()` and `event:list` work as usual. `boot()` registers them, so keep the `parent::boot()` call.

### Reliable delivery

If the process dies between the commit and the listeners, an ordinary event is lost. With [toshkq93/laravel-outbox](https://github.com/toshkq93/laravel-outbox) installed, an event that implements its `ShouldBeOutboxed` is stored in the same transaction as your data and delivered afterwards by `outbox:relay`. `$listen` stays the same, and this package does not require the outbox.

## Generating code into a module

[toshkq93/laravel-layers](https://github.com/toshkq93/laravel-layers) 1.3+ generates an API from a model straight into a module, with only the output DTOs in the public `Data/`:

```bash
php artisan make:layers Invoice --all --module=Billing
```

## Checking the boundaries

```bash
php artisan modules:check
```

```
  Module dependencies
        missing-dependency  Shipping depends on Warehouse, which does not exist.

  modules/Billing/Services/InvoiceService.php
     21 internal            Billing uses Modules\Catalog\Models\Product, which is internal to Catalog.
     34 undeclared          Billing uses Modules\Shipping\Contracts\Tracker, but Shipping is not in its $dependsOn.

  modules/Billing/Events/InvoiceSent.php
     12 leak                InvoiceSent::$invoice exposes Modules\Billing\Models\Invoice, which is internal to Billing.
```

| Violation | Meaning |
|-----------|---------|
| `internal` | a class outside the public API of another module is used |
| `leak` | the public API of a module exposes an internal class of the same module |
| `undeclared` | a module is used that is not in `$dependsOn` |
| `missing-dependency` | `$dependsOn` names a module that does not exist |
| `cycle` | modules depend on each other in a circle (`Billing -> Catalog -> Billing`) |

The command exits with 1 when it finds violations. A class used several times in a file is reported once, at its first use. `--format=json` is for scripts, `--format=github` shows violations as annotations in a pull request:

```yaml
- run: php artisan modules:check --format=github
```

### Leaks

A module that receives `InvoiceSent` with `public Invoice $invoice` works with the `Invoice` model without ever naming it, so the `internal` rule cannot see it. `leak` reports it on the side of the publisher. It looks at the classes in the public API of a module and at what they show to others:

- types of public and protected properties, promoted ones included;
- parameter and return types of public and protected methods;
- `extends` and `implements`.

Private members, method bodies, attributes and PHPDoc are not leaks. Neither are constructor parameters that are not promoted to a visible property: a public service may have internal dependencies injected.

To fix a leak, pass an id or a DTO from `Data/` instead. If the class is meant for other modules, make it public: move it to a public folder or add its folder to the public API. The usual case is an enum in a DTO. The output DTOs of laravel-layers have the enums your model casts to, so keep those enums in `Data/` or add `Enums` to `public`.

To turn the rule off:

```php
// config/boundaries.php
'check_leaks' => false,
```

### The application's own code

By default only the modules are checked, and `app/` may use anything in them. To hold it to the public API as well, turn on `check_app`:

```php
// config/boundaries.php
'check_app' => true,
```

```
  app/Http/Controllers/ShopController.php
     18 internal            The application uses Modules\Catalog\Models\Product, which is internal to Catalog.
```

`app/` declares no dependencies: it may use every module, but only its public API. Modules kept in `app/Modules` are still checked as modules. In the JSON output and the baseline the `module` of these violations is `app`.

### Existing applications

Save the violations you already have and fail only on new ones:

```bash
php artisan modules:check --generate-baseline   # writes modules-baseline.json; commit it
```

An entry is a class used (or exposed, for `leak`) in a file, without the line number, so editing the file does not bring it back. When you fix a violation, the command tells you that the baseline has entries to remove. `--no-baseline` reports everything.

When a new version of the package adds a rule, like `leak` in 0.2.0, the same command saves what the rule finds, and you can fix it later.

### In your tests

```php
use Toshkq93\Boundaries\Testing\AssertsModuleBoundaries;

class ArchitectureTest extends TestCase
{
    use AssertsModuleBoundaries;

    public function test_modules_respect_their_boundaries(): void
    {
        $this->assertModuleBoundaries();        // assertModuleBoundaries(baseline: false) ignores the baseline
    }
}
```

### What is not checked

- `app/`, unless `check_app` is on, and other code outside the modules: `routes/`, `database/`, `config/`, `tests/`.
- The `tests` directories of modules and `app/` (`exclude` in the config), Blade views, `vendor` and `node_modules`.
- Imports that are not used, and names that appear only in PHPDoc.
- Links without a class name: class names in strings, another module's tables, config keys, routes and container aliases.

## Dependency graph

```bash
php artisan modules:graph
```

```
  Billing
    -> Catalog
         Contracts: ProductCatalog
         Data: ProductData
    -> Users  unused: no class of it is used

  Catalog
    no dependencies

  Shipping
    -> Billing  undeclared: not in $dependsOn
         Events: InvoicePaid
         internal: Models\Invoice

  Users
    no dependencies

  4 modules, 3 dependencies, 1 unused, 1 undeclared.
```

The graph compares `$dependsOn` with the code: which modules a module is linked to, and through which part of their public API (`Contracts`, `Events`, `Data` or the entries of `$public`). It points out:

- `unused`: in `$dependsOn`, but no class of that module is used. The link may still be one without a class name, such as a route or a table, so check before you remove it;
- `undeclared`: used, but not in `$dependsOn`;
- `missing`: in `$dependsOn`, but there is no such module;
- cycles. Unlike `modules:check`, undeclared links count here too: declaring them would close the cycle.

The command only shows. It exits with 0 whatever it finds; failing CI is the job of `modules:check`.

| Format | Use |
|--------|-----|
| `--format=text` | the default |
| `--format=mermaid` | paste into a ` ```mermaid ` block in Markdown on GitHub |
| `--format=dot` | Graphviz: `php artisan modules:graph --format=dot \| dot -Tsvg > modules.svg` |
| `--format=json` | scripts: `modules`, `dependencies` (`from`, `to`, `status`, `cyclic`, `via`, `internal`) and `cycles` |

In mermaid and dot, unused links are dashed, and undeclared, missing, internal and cyclic ones are red.

## Automatic registration

Every directory in `modules/` is a module. Its provider, `Modules\{Name}\Providers\{Name}ServiceProvider`, is registered when the application starts. Modules come after the modules they depend on, otherwise by name. Unknown dependencies are ignored at runtime, and a cycle does not stop the application: `modules:list` and `modules:check` are where you see them.

A directory without that provider is still listed by `modules:list` ("not found"), but nothing is registered for it.

To register providers yourself (for example in `bootstrap/providers.php`), turn it off:

```php
// config/boundaries.php
'auto_register' => false,
```

## Configuration

```php
return [
    'path' => 'modules',                            // relative to the application root, or absolute
    'namespace' => 'Modules',                       // modules/Billing → Modules\Billing
    'auto_register' => true,
    'public' => ['Contracts', 'Events', 'Data'],    // public API folders, created by make:module
    'check_leaks' => true,                          // the public API may not expose internal classes
    'check_app' => false,                           // hold app/ to the public API of the modules
    'exclude' => ['tests', 'Tests'],                // directories modules:check skips
    'baseline' => 'modules-baseline.json',          // known violations
];
```

To keep modules inside `app/`, set `'path' => 'app/Modules'` and `'namespace' => 'App\\Modules'`: the existing `"App\\": "app/"` entry already loads them, so `make:module` does not touch `composer.json`.

## Stubs

`php artisan vendor:publish --tag=boundaries-stubs` copies the stubs to `stubs/boundaries/module`: `provider.stub`, `routes-web.stub`, `routes-api.stub`, `config.stub`. `make:module` uses a published stub over its own. Placeholders: `{{ name }}` (`OrderHistory`), `{{ namespace }}` (`Modules\OrderHistory`), `{{ alias }}` (`order_history`), `{{ slug }}` (`order-history`).

## Testing

```bash
composer test       # PHPUnit
composer analyse    # PHPStan + Larastan, level max
composer format     # Pint
```

## License

MIT. See [LICENSE](LICENSE).
