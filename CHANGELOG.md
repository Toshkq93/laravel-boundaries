# Changelog

All notable changes to this package are documented here.
The format follows [Keep a Changelog](https://keepachangelog.com/en/1.1.0/), and versions follow [Semantic Versioning](https://semver.org/).

## [Unreleased]

## [0.2.0] - 2026-12-25

### Upgrading from 0.1.0

`modules:check` and `assertModuleBoundaries()` have a new rule, `leak`, which is on by default. **CI may fail after the update** if the public API of a module exposes its internal classes. To update without fixing everything at once, save what it finds in the baseline and commit the file:

```bash
php artisan modules:check --generate-baseline
```

Later runs fail only on new violations. Run `modules:check` before that: the command saves every current violation, not only the leaks. `'check_leaks' => false` in `config/boundaries.php` turns the rule off.

A module provider that already has a `$listen` property must declare it as `protected array $listen` (or `public array`). Its events are now registered by `ModuleServiceProvider`, so remove your own registration of them.

### Added

- `leak` violation: a class in the public API of a module exposes an internal class of the same module in the type of a public or protected property, in a parameter or return type of a public or protected method, or through `extends` or `implements` (`public Invoice $invoice` in an event). Constructor parameters count only when promoted to a public or protected property. Works with the baseline and all output formats.
- Config `boundaries.check_leaks` (on by default).
- `$listen` in `ModuleServiceProvider`: listeners of the module by event, registered in `boot()` (`bootListeners()`). Listeners are not discovered. Events that implement `ShouldBeOutboxed` of toshkq93/laravel-outbox work without a dependency on it.
- `modules:graph --format=text|mermaid|dot|json`: links between the modules from `$dependsOn` and from the code, with the contracts, events and data they go through. Points out unused, undeclared and missing dependencies and cycles. Always exits with 0 when the code can be read.
- `Module::publicEntry()`: the entry of the public API that covers a class.
- README: communication between modules through contracts (`$bindings`, `$singletons`) and events.

### Changed

- The provider stub has examples of `$bindings` and `$listen`. Published stubs are not changed.

### Internal

- Collecting references moved from `BoundaryChecker` to `ModuleScanner`, which `modules:check` and `modules:graph` share. The constructor of `BoundaryChecker` and the return type of `ReferenceFinder::find()` changed.

## [0.1.0] - 2026-12-25

### Added

- `make:module Billing`: creates `modules/Billing` with `Providers/BillingServiceProvider.php`, `routes/web.php`, `routes/api.php`, `config/billing.php`, `database/migrations`, `lang` and the public API folders (`Contracts`, `Events`, `Data`). The first run adds `"Modules\\": "modules/"` to the PSR-4 autoload of `composer.json`, leaving the rest of the file as it was, and runs `composer dump-autoload`. It skips `composer.json` when an existing entry already loads the namespace, and warns when the namespace is mapped to another directory. `--force` writes the files of an existing module again. Published stubs (`stubs/boundaries/module`) win over the package's.
- `ModuleServiceProvider`, the base provider of a module: merges `config/*.php` (`config/billing.php` as `billing`, other files as `billing.<file>`), loads `routes/web.php` (`web` group) and `routes/api.php` (`api` group, `/api` prefix, `$apiPrefix`), migrations from `database/migrations` and translations from `lang` (`billing::` namespace and JSON). `$dependsOn` lists the modules the module uses. `moduleName()`, `moduleAlias()` and `modulePath()` can be overridden.
- Automatic registration of module providers (`Modules\{Name}\Providers\{Name}ServiceProvider`), with every module after the modules it depends on. `boundaries.auto_register` turns it off.
- `modules:list`: modules with namespace, path, provider and dependencies, flagging missing providers and dependencies; `--json` for scripts.
- `modules:check`: finds classes, functions and constants used across modules with php-parser and reports the use of another module's internals, modules missing from `$dependsOn`, dependencies on modules that do not exist, and dependency cycles. Exits with 1 on violations. `--format=text|json|github`.
- `boundaries.check_app` (off by default): `modules:check` and `assertModuleBoundaries()` also check `app/`, which may use only the public API of the modules.
- Baseline of known violations: `modules:check --generate-baseline` writes `modules-baseline.json`, later runs fail only on new violations. `--no-baseline` reports all of them.
- `$public` in the module service provider: the public API of one module, as folders or single classes, instead of `boundaries.public`.
- `Testing\AssertsModuleBoundaries` with `assertModuleBoundaries()` for the application's tests.
- `Modules\ModuleRegistry` and `Modules\Module` to read the modules from code.
- Config `config/boundaries.php`: `path`, `namespace`, `auto_register`, `public`, `check_app`, `exclude`, `baseline`.

### Fixed

- CI ran every job on the default PHP version of `setup-php` instead of the one in the matrix.

### Internal

- CI: PHP 8.2–8.4 × Laravel 11–13 × lowest/stable dependencies; PHPStan + Larastan at level max and Pint.
