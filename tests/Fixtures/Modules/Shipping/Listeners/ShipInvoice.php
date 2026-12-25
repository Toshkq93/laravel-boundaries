<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Fixtures\Modules\Shipping\Listeners;

use Toshkq93\Boundaries\Tests\Fixtures\Modules\Billing\Events\InvoicePaid;

class ShipInvoice
{
    public function handle(InvoicePaid $event): void
    {
        $event->handledBy[] = 'handle';
    }

    public function notify(InvoicePaid $event): void
    {
        $event->handledBy[] = 'notify';
    }
}
