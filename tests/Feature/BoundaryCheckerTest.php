<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Feature;

use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Toshkq93\Boundaries\Checking\BoundaryChecker;
use Toshkq93\Boundaries\Checking\Violation;
use Toshkq93\Boundaries\Modules\ModuleRegistry;
use Toshkq93\Boundaries\Tests\CreatesModules;
use Toshkq93\Boundaries\Tests\TestCase;

class BoundaryCheckerTest extends TestCase
{
    use CreatesModules;

    protected function setUp(): void
    {
        parent::setUp();
        $this->setUpApplicationRoot();
    }

    protected function tearDown(): void
    {
        $this->tearDownApplicationRoot();
        parent::tearDown();
    }

    /**
     * @return list<string> "type file:line target"
     */
    private function check(): array
    {
        return array_map(
            fn (Violation $v): string => trim($v->type->value.' '.($v->file === null ? '' : $v->file.':'.$v->line).' ')
                .' '.$this->readable($v->target),
            $this->app->make(BoundaryChecker::class)->check(),
        );
    }

    public function test_public_api_of_a_declared_dependency_is_allowed(): void
    {
        $this->module('Catalog');
        $this->module('Billing', ['Catalog'], ['Services/Invoices.php' => <<<'PHP'
            <?php
            namespace Modules\Billing\Services;

            use Modules\Catalog\Contracts\ProductCatalog;
            use Modules\Catalog\Data;
            use Modules\Billing\Models\Invoice;

            class Invoices
            {
                public function __construct(private ProductCatalog $catalog) {}

                public function create(Data\ProductData $product): Invoice
                {
                    event(new \Modules\Catalog\Events\Sold($product));

                    return new Invoice;
                }
            }
            PHP]);

        $this->assertSame([], $this->check());
    }

    public function test_internals_and_undeclared_modules_are_reported_once_per_file(): void
    {
        $this->module('Catalog');
        $this->module('Shipping');
        $this->module('Billing', ['Catalog'], ['Services/Invoices.php' => <<<'PHP'
            <?php
            namespace Modules\Billing\Services;

            use Modules\Catalog\Models\Product;
            use Modules\Shipping\Contracts\Tracker;
            use Modules\Shipping\Models\Parcel;

            class Invoices
            {
                public function create(Product $product, Tracker $tracker): Product
                {
                    return Parcel::find(1);
                }
            }
            PHP]);

        $this->assertSame([
            'internal modules/Billing/Services/Invoices.php:10 Modules\Catalog\Models\Product',
            'undeclared modules/Billing/Services/Invoices.php:10 Modules\Shipping\Contracts\Tracker',
            'undeclared modules/Billing/Services/Invoices.php:12 Modules\Shipping\Models\Parcel',
            'internal modules/Billing/Services/Invoices.php:12 Modules\Shipping\Models\Parcel',
        ], $this->check());
    }

    #[DataProvider('usages')]
    public function test_finds_every_kind_of_usage(string $code): void
    {
        $this->module('Catalog');
        $this->module('Billing', ['Catalog'], [
            'Code.php' => "<?php\nnamespace Modules\\Billing;\nuse Modules\\Catalog\\Internal\\X;\n{$code}\n",
        ]);

        $this->assertSame(['internal modules/Billing/Code.php:4 Modules\Catalog\Internal\X'], $this->check());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function usages(): array
    {
        return [
            'new' => ['new X;'],
            'static call' => ['X::run();'],
            'class constant' => ['$a = X::class;'],
            'extends' => ['class A extends X {}'],
            'implements' => ['class A implements X {}'],
            'trait' => ['class A { use X; }'],
            'attribute' => ['#[X] class A {}'],
            'property type' => ['class A { public ?X $x; }'],
            'union return type' => ['function f(): X|int {}'],
            'instanceof' => ['$a instanceof X;'],
            'catch' => ['try {} catch (X $e) {}'],
            'fully qualified' => ['new \Modules\Catalog\Internal\X;'],
        ];
    }

    public function test_finds_imported_functions(): void
    {
        $this->module('Catalog');
        $this->module('Billing', ['Catalog'], [
            'Code.php' => "<?php\nnamespace Modules\\Billing;\nuse function Modules\\Catalog\\price;\nprice(1);\n",
        ]);

        $this->assertSame(['internal modules/Billing/Code.php:4 Modules\Catalog\price'], $this->check());
    }

    public function test_unused_imports_tests_and_views_are_not_checked(): void
    {
        $this->module('Catalog');
        $use = "<?php\nnamespace Modules\\Billing;\nuse Modules\\Catalog\\Models\\Product;\n";

        $this->module('Billing', ['Catalog'], [
            'Unused.php' => $use,
            'tests/Feature/InvoiceTest.php' => $use.'new Product;',
            'resources/views/invoice.blade.php' => '<?php new \Modules\Catalog\Models\Product; ?>',
        ]);

        $this->assertSame([], $this->check());

        config()->set('boundaries.exclude', []);
        $this->assertSame(
            ['internal modules/Billing/tests/Feature/InvoiceTest.php:4 Modules\Catalog\Models\Product'],
            $this->check(),
        );
    }

    public function test_a_module_can_set_its_own_public_api(): void
    {
        $this->module('Catalog', public: ['Services/Open', 'Facades/Catalog']);
        $this->module('Billing', ['Catalog'], ['Code.php' => <<<'PHP'
            <?php
            namespace Modules\Billing;
            new \Modules\Catalog\Services\Open\Search;
            new \Modules\Catalog\Facades\Catalog;
            new \Modules\Catalog\Services\OpenButNot;
            new \Modules\Catalog\Contracts\ProductCatalog;
            PHP]);

        $this->assertSame([
            'internal modules/Billing/Code.php:5 Modules\Catalog\Services\OpenButNot',
            'internal modules/Billing/Code.php:6 Modules\Catalog\Contracts\ProductCatalog',
        ], $this->check());
    }

    public function test_modules_with_a_common_name_prefix_are_told_apart(): void
    {
        $this->module('Order');
        $this->module('OrderHistory', [], [
            'Code.php' => "<?php\nnew \\Modules\\OrderHistory\\Models\\Entry;\nnew \\Modules\\Order\\Contracts\\Orders;",
        ]);

        $this->assertSame(['undeclared modules/OrderHistory/Code.php:3 Modules\Order\Contracts\Orders'], $this->check());
    }

    public function test_reports_missing_dependencies_and_each_cycle_once(): void
    {
        $this->module('A', ['B']);
        $this->module('B', ['C', 'Ghost']);
        $this->module('C', ['A', 'D']);
        $this->module('D', ['C']);
        $this->module('E', ['A']);
        $this->module('F', ['F']);

        $this->assertSame([
            'missing-dependency Ghost',
            'cycle A -> B -> C -> A',
            'cycle C -> D -> C',
            'cycle F -> F',
        ], $this->check());
    }

    public function test_the_application_is_checked_only_when_turned_on(): void
    {
        $this->module('Catalog');
        $this->module('Billing', public: ['Facades/Billing']);
        $this->write('app/Http/Controllers/ShopController.php', <<<'PHP'
            <?php
            namespace App\Http\Controllers;
            new \Modules\Catalog\Contracts\ProductCatalog;
            new \Modules\Catalog\Models\Product;
            new \Modules\Billing\Facades\Billing;
            new \Modules\Billing\Contracts\Invoices;
            PHP);
        $this->write('app/Tests/ShopTest.php', "<?php\nnew \\Modules\\Catalog\\Models\\Product;");

        $this->assertSame([], $this->check());

        config()->set('boundaries.check_app', true);
        $this->assertSame([
            'internal app/Http/Controllers/ShopController.php:4 Modules\Catalog\Models\Product',
            'internal app/Http/Controllers/ShopController.php:6 Modules\Billing\Contracts\Invoices',
        ], $this->check());
    }

    public function test_modules_inside_app_are_not_checked_as_the_application(): void
    {
        config()->set('boundaries.check_app', true);
        config()->set('boundaries.path', 'app/Modules');
        $this->write('app/Modules/Catalog/Services/Prices.php', "<?php\nnew \\Modules\\Catalog\\Models\\Product;");
        $this->write('app/Http/Modules/Shop.php', "<?php\nnew \\Modules\\Catalog\\Models\\Product;");
        $this->app->make(ModuleRegistry::class)->flush();

        $this->assertSame(['internal app/Http/Modules/Shop.php:2 Modules\Catalog\Models\Product'], $this->check());
    }

    public function test_checking_an_application_without_an_app_directory(): void
    {
        config()->set('boundaries.check_app', true);
        $this->module('Billing');

        $this->assertSame([], $this->check());
    }

    public function test_a_file_with_a_syntax_error_stops_the_check(): void
    {
        $this->module('Billing', [], ['Broken.php' => '<?php class {']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Broken.php');

        $this->check();
    }
}
