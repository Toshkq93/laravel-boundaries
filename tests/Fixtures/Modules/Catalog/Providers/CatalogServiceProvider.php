<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Providers;

use Toshkq93\Boundaries\ModuleServiceProvider;
use Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Contracts\Currencies;
use Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Contracts\ProductCatalog;
use Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Services\ConfigCurrencies;
use Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Services\FixedPriceCatalog;

class CatalogServiceProvider extends ModuleServiceProvider
{
    /** @var array<class-string, class-string> */
    public array $bindings = [
        ProductCatalog::class => FixedPriceCatalog::class,
    ];

    /** @var array<class-string, class-string> */
    public array $singletons = [
        Currencies::class => ConfigCurrencies::class,
    ];
}
