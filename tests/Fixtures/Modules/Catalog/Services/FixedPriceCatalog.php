<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Services;

use Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Contracts\ProductCatalog;

class FixedPriceCatalog implements ProductCatalog
{
    public function price(int $productId): int
    {
        return $productId * 100;
    }
}
