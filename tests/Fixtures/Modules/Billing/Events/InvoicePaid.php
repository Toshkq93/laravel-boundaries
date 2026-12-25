<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Fixtures\Modules\Billing\Events;

class InvoicePaid
{
    /** @var list<string> listeners that have handled the event */
    public array $handledBy = [];

    public function __construct(public readonly int $invoiceId) {}
}
