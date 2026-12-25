<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Fixtures\Modules\Shipping\Providers;

use Toshkq93\Boundaries\ModuleServiceProvider;
use Toshkq93\Boundaries\Tests\Fixtures\Modules\Billing\Events\InvoicePaid;
use Toshkq93\Boundaries\Tests\Fixtures\Modules\Shipping\Listeners\ShipInvoice;

class ShippingServiceProvider extends ModuleServiceProvider
{
    protected array $dependsOn = ['Billing', 'Warehouse'];

    protected array $listen = [
        InvoicePaid::class => [
            ShipInvoice::class,
            ShipInvoice::class.'@notify',
            ShipInvoice::class,
        ],
    ];
}
