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

    #[DataProvider('leaks')]
    public function test_the_public_api_may_not_expose_internal_classes(string $declaration): void
    {
        $this->module('Billing', [], [
            'Events/Paid.php' => "<?php\nnamespace Modules\\Billing\\Events;\nuse Modules\\Billing\\Models\\Invoice;\n{$declaration}\n",
        ]);

        $this->assertSame(['leak modules/Billing/Events/Paid.php:4 Modules\Billing\Models\Invoice'], $this->check());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function leaks(): array
    {
        return [
            'public property' => ['class Paid { public Invoice $invoice; }'],
            'protected property' => ['class Paid { protected ?Invoice $invoice; }'],
            'property without visibility' => ['class Paid { readonly Invoice $invoice; }'],
            'promoted property' => ['class Paid { public function __construct(public readonly Invoice $invoice) {} }'],
            'promoted readonly property' => ['class Paid { public function __construct(readonly Invoice $invoice) {} }'],
            'promoted property of a private constructor' => ['class Paid { private function __construct(public Invoice $invoice) {} }'],
            'parameter' => ['class Paid { public static function from(Invoice $invoice): self {} }'],
            'return type' => ['class Paid { function invoice(): Invoice|int|null {} }'],
            'interface method' => ['interface Paid { public function find(int $id): ?Invoice; }'],
            'trait method' => ['trait Paid { protected function invoice(): Invoice {} }'],
            'extends' => ['class Paid extends Invoice {}'],
            'interface extends' => ['interface Paid extends \Countable, Invoice {}'],
            'implements' => ['class Paid implements Invoice {}'],
            'enum implements' => ['enum Paid implements Invoice {}'],
        ];
    }

    #[DataProvider('hidden')]
    public function test_internals_that_are_not_in_a_visible_signature_are_no_leak(string $declaration): void
    {
        $this->module('Billing', [], [
            'Events/Paid.php' => "<?php\nnamespace Modules\\Billing\\Events;\nuse Modules\\Billing\\Models\\Invoice;\n{$declaration}\n",
        ]);

        $this->assertSame([], $this->check());
    }

    /**
     * @return array<string, array{string}>
     */
    public static function hidden(): array
    {
        return [
            'private property' => ['class Paid { private Invoice $invoice; }'],
            'private promoted property' => ['class Paid { public function __construct(private readonly Invoice $invoice) {} }'],
            'constructor parameter' => ['class Paid { public function __construct(Invoice $invoice) {} }'],
            'private method' => ['class Paid { private function invoice(Invoice $invoice): Invoice {} }'],
            'method body' => ['class Paid { public function total(): int { return Invoice::query()->sum("total"); } }'],
            'closure' => ['class Paid { public function f(): \Closure { return fn (Invoice $i): Invoice => $i; } }'],
            'anonymous class' => ['class Paid { public function f(): object { return new class { public Invoice $i; }; } }'],
            'attribute' => ['#[Invoice] class Paid { #[Invoice] public int $id; }'],
        ];
    }

    public function test_only_the_public_api_is_checked_for_leaks_and_public_classes_do_not_leak(): void
    {
        $files = [
            'Services/Invoices.php' => "<?php\nnamespace Modules\\Billing\\Services;\nclass Invoices { public \\Modules\\Billing\\Models\\Invoice \$invoice; }",
            'Contracts/Payments.php' => <<<'PHP'
                <?php
                namespace Modules\Billing\Contracts;
                interface Payments
                {
                    public function pay(\Modules\Billing\Data\PaymentData $data): static;
                    public function last(): self;
                    public function status(): \Modules\Billing\Enums\Status;
                }
                PHP,
        ];
        $this->module('Billing', [], $files);
        $this->assertSame(['leak modules/Billing/Contracts/Payments.php:7 Modules\Billing\Enums\Status'], $this->check());

        config()->set('boundaries.public', ['Contracts', 'Data', 'Enums']);
        $this->assertSame([], $this->check());

        config()->set('boundaries.public', ['Contracts', 'Data', 'Enums', 'Services/Invoices']);
        $this->assertSame(['leak modules/Billing/Services/Invoices.php:3 Modules\Billing\Models\Invoice'], $this->check());

        config()->set('boundaries.check_leaks', false);
        $this->assertSame([], $this->check());
    }

    public function test_leaks_use_the_public_api_of_the_module(): void
    {
        $this->module('Billing', [], [
            'Services/Open/Invoices.php' => "<?php\nnamespace Modules\\Billing\\Services\\Open;\nclass Invoices { public \\Modules\\Billing\\Data\\InvoiceData \$invoice; }",
            'Events/Paid.php' => "<?php\nnamespace Modules\\Billing\\Events;\nclass Paid { public \\Modules\\Billing\\Models\\Invoice \$invoice; }",
        ], public: ['Services/Open']);

        $this->assertSame(['leak modules/Billing/Services/Open/Invoices.php:3 Modules\Billing\Data\InvoiceData'], $this->check());
    }

    public function test_a_foreign_internal_class_in_the_public_api_is_internal_not_a_leak(): void
    {
        $this->module('Catalog');
        $this->module('Billing', ['Catalog'], [
            'Events/Paid.php' => "<?php\nnamespace Modules\\Billing\\Events;\nclass Paid { public \\Modules\\Catalog\\Models\\Product \$p; }",
        ]);

        $this->assertSame(['internal modules/Billing/Events/Paid.php:3 Modules\Catalog\Models\Product'], $this->check());
    }

    /** Shape of what make:layers of toshkq93/laravel-layers generates. */
    public function test_output_dtos_of_laravel_layers_do_not_leak(): void
    {
        $this->module('Billing', [], ['Data/Output/InvoiceData.php' => <<<'PHP'
            <?php

            declare(strict_types=1);

            namespace Modules\Billing\Data\Output;

            use Carbon\CarbonInterface;
            use Spatie\LaravelData\Attributes\MapName;
            use Spatie\LaravelData\Mappers\SnakeCaseMapper;
            use Spatie\LaravelData\Optional;
            use Toshkq93\LaravelLayers\Data\OutputData;

            #[MapName(SnakeCaseMapper::class)]
            class InvoiceData extends OutputData
            {
                public int $id;

                public ?CarbonInterface $paidAt;

                /** @var array<array-key, mixed>|null */
                public ?array $meta;

                public CustomerData|Optional|null $customer;
            }
            PHP]);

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
