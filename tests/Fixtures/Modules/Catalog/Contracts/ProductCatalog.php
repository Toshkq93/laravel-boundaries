<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Fixtures\Modules\Catalog\Contracts;

interface ProductCatalog
{
    public function price(int $productId): int;
}
