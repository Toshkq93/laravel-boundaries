# Laravel Boundaries

[![tests](https://github.com/toshkq93/laravel-boundaries/actions/workflows/tests.yml/badge.svg)](https://github.com/toshkq93/laravel-boundaries/actions/workflows/tests.yml)
[![Latest Version](https://img.shields.io/packagist/v/toshkq93/laravel-boundaries.svg)](https://packagist.org/packages/toshkq93/laravel-boundaries)
[![License](https://img.shields.io/packagist/l/toshkq93/laravel-boundaries.svg)](LICENSE)

A modular monolith for Laravel whose module boundaries are declared and checked.

Splitting an application into `modules/Billing`, `modules/Catalog` and so on is easy. Keeping `Billing` from reaching into the internals of `Catalog` a year later is not: nothing in Laravel stops it. This package gives every module its own service provider, a list of the modules it may use (`$dependsOn`) and a public API (`Contracts/`, `Events/`, `Data/`). `modules:check` reads your code and fails CI when a module uses another module's internals, a module it did not declare, or when dependencies form a cycle.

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

    public function register(): void
    {
        parent::register();

        $this->app->bind(PaymentGateway::class, StripeGateway::class);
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

protected function bootRoutes(): void              // registerConfig(), bootMigrations(), bootTranslations() too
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
```

| Violation | Meaning |
|-----------|---------|
| `internal` | a class outside the public API of another module is used |
| `undeclared` | a module is used that is not in `$dependsOn` |
| `missing-dependency` | `$dependsOn` names a module that does not exist |
| `cycle` | modules depend on each other in a circle (`Billing -> Catalog -> Billing`) |

The command exits with 1 when it finds violations. A class used several times in a file is reported once, at its first use. `--format=json` is for scripts, `--format=github` shows violations as annotations in a pull request:

```yaml
- run: php artisan modules:check --format=github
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

An entry is a class used in a file, without the line number, so editing the file does not bring it back. When you fix a violation, the command tells you that the baseline has entries to remove. `--no-baseline` reports everything.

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
    'check_app' => false,                           // hold app/ to the public API of the modules
    'exclude' => ['tests', 'Tests'],                // directories modules:check skips
    'baseline' => 'modules-baseline.json',          // known violations
];
```

To keep modules inside `app/`, set `'path' => 'app/Modules'` and `'namespace' => 'App\\Modules'`: the existing `"App\\": "app/"` entry already loads them, so `make:module` does not touch `composer.json`.

## Stubs

`php artisan vendor:publish --tag=boundaries-stubs` copies the stubs to `stubs/boundaries/module`: `provider.stub`, `routes-web.stub`, `routes-api.stub`, `config.stub`. `make:module` uses a published stub over its own. Placeholders: `{{ name }}` (`OrderHistory`), `{{ namespace }}` (`Modules\OrderHistory`), `{{ alias }}` (`order_history`), `{{ slug }}` (`order-history`).

## Roadmap

- Communication between modules through events and contracts; dependency graph.

## Testing

```bash
composer test       # PHPUnit
composer analyse    # PHPStan + Larastan, level max
composer format     # Pint
```

## License

MIT. See [LICENSE](LICENSE).
