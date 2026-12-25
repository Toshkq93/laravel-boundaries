<?php

return [

    /*
    |--------------------------------------------------------------------------
    | Modules directory and namespace
    |--------------------------------------------------------------------------
    |
    | Every subdirectory of `path` is a module: modules/Billing holds the
    | classes of the `Modules\Billing` namespace. The path is relative to the
    | application root (an absolute path works too). make:module adds the
    | matching PSR-4 entry ("Modules\\": "modules/") to composer.json.
    |
    */

    'path' => 'modules',

    'namespace' => 'Modules',

    /*
    |--------------------------------------------------------------------------
    | Automatic registration
    |--------------------------------------------------------------------------
    |
    | Register the service provider of every module
    | ({namespace}\Billing\Providers\BillingServiceProvider) without listing
    | it in bootstrap/providers.php. Modules are registered after the modules
    | they depend on ($dependsOn).
    |
    */

    'auto_register' => true,

    /*
    |--------------------------------------------------------------------------
    | Public API
    |--------------------------------------------------------------------------
    |
    | Folders of a module that other modules may use. Everything else is
    | internal to the module. make:module creates these folders. A module can
    | set its own list in its service provider ($public).
    |
    */

    'public' => ['Contracts', 'Events', 'Data'],

    /*
    |--------------------------------------------------------------------------
    | Boundary check
    |--------------------------------------------------------------------------
    |
    | modules:check skips the `exclude` directories of every module: tests may
    | use factories and models of other modules. `baseline` is the file with
    | the known violations (modules:check --generate-baseline), relative to
    | the application root.
    |
    | With `check_leaks` on, the public API of a module may not expose the
    | internal classes of the module in its public and protected signatures
    | (`public Invoice $invoice` in an event).
    |
    | With `check_app` on, the application's own code in app/ is checked too:
    | it may use any module, but only its public API.
    |
    */

    'check_leaks' => true,

    'check_app' => false,

    'exclude' => ['tests', 'Tests'],

    'baseline' => 'modules-baseline.json',

];
