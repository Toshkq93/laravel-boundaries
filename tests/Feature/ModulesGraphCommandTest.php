<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Toshkq93\Boundaries\Tests\CreatesModules;
use Toshkq93\Boundaries\Tests\TestCase;

class ModulesGraphCommandTest extends TestCase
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

    private function graph(string $format = 'text', int $expected = 0): string
    {
        $this->assertSame($expected, Artisan::call('modules:graph', ['--format' => $format]));

        return $this->readable(Artisan::output());
    }

    /** Billing -> Catalog is fine, Billing -> Users unused, Shipping -> Billing undeclared, Shipping -> Ghost missing. */
    private function modules(): void
    {
        $this->module('Catalog', public: ['Contracts', 'Data', 'Facades/Catalog']);
        $this->module('Users');
        $this->module('Billing', ['Users', 'Catalog'], [
            'A.php' => "<?php\nnew \\Modules\\Catalog\\Data\\Output\\ProductData;\nnew \\Modules\\Catalog\\Facades\\Catalog;\n",
            'B.php' => "<?php\n\\Modules\\Catalog\\Contracts\\ProductCatalog::class;\nnew \\Modules\\Catalog\\Data\\Output\\ProductData;\n",
        ]);
        $this->module('Shipping', ['Ghost'], [
            'A.php' => "<?php\n\\Modules\\Billing\\Events\\InvoicePaid::class;\nnew \\Modules\\Billing\\Models\\Invoice;\n",
        ]);
    }

    public function test_text(): void
    {
        $this->modules();

        $this->assertSame(<<<'TEXT'

              Billing
                -> Catalog
                     Contracts: ProductCatalog
                     Data: Output\ProductData
                     Facades/Catalog: Facades\Catalog
                -> Users  unused: no class of it is used

              Catalog
                no dependencies

              Shipping
                -> Billing  undeclared: not in $dependsOn
                     Events: InvoicePaid
                     internal: Models\Invoice
                -> Ghost  missing: no such module

              Users
                no dependencies

              4 modules, 4 dependencies, 1 unused, 1 undeclared, 1 missing.


            TEXT, $this->graph());
    }

    public function test_json(): void
    {
        $this->modules();
        $json = $this->graph('json');
        $data = json_decode($json, true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(['Billing', 'Catalog', 'Shipping', 'Users'], $data['modules']);
        $this->assertSame([], $data['cycles']);
        $this->assertSame(['ok', 'unused', 'undeclared', 'missing'], array_column($data['dependencies'], 'status'));
        $this->assertStringContainsString('"via": {}', $json);

        Artisan::call('modules:graph', ['--format' => 'json']);
        $raw = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([
            'from' => 'Shipping',
            'to' => 'Billing',
            'status' => 'undeclared',
            'cyclic' => false,
            'via' => ['Events' => [$this->rootNamespace.'\\Billing\\Events\\InvoicePaid']],
            'internal' => [$this->rootNamespace.'\\Billing\\Models\\Invoice'],
        ], $raw['dependencies'][2]);
    }

    public function test_mermaid(): void
    {
        $this->modules();

        $this->assertSame(<<<'TEXT'
            graph LR
                module_Billing["Billing"]
                module_Catalog["Catalog"]
                module_Shipping["Shipping"]
                module_Users["Users"]
                module_Ghost["Ghost"]
                module_Billing -->|"Contracts, Data, Facades/Catalog"| module_Catalog
                module_Billing -.->|"unused"| module_Users
                module_Shipping -->|"undeclared: Events, internal"| module_Billing
                module_Shipping -->|"missing"| module_Ghost
                linkStyle 2,3 stroke:red

            TEXT, $this->graph('mermaid'));
    }

    public function test_dot(): void
    {
        $this->modules();

        $this->assertSame(<<<'TEXT'
            digraph modules {
                rankdir=LR;
                node [shape=box];
                "Billing";
                "Catalog";
                "Shipping";
                "Users";
                "Ghost" [style=dashed];
                "Billing" -> "Catalog" [label="Contracts, Data, Facades/Catalog"];
                "Billing" -> "Users" [label="unused", style=dashed];
                "Shipping" -> "Billing" [label="undeclared: Events, internal", color=red];
                "Shipping" -> "Ghost" [label="missing", color=red];
            }

            TEXT, $this->graph('dot'));
    }

    public function test_cycles_count_undeclared_links_and_do_not_fail_the_command(): void
    {
        $this->module('A', ['B'], ['A.php' => "<?php\nnew \\Modules\\B\\Data\\X;"]);
        $this->module('B', [], ['B.php' => "<?php\nnew \\Modules\\A\\Data\\X;"]);
        $this->module('C', ['A'], ['C.php' => "<?php\nnew \\Modules\\A\\Data\\X;"]);

        $output = $this->graph();
        $this->assertStringContainsString("  Cycles\n    A -> B -> A\n", $output);
        $this->assertStringContainsString('-> A  undeclared: not in $dependsOn, in a cycle', $output);
        $this->assertStringContainsString('3 modules, 3 dependencies, 1 undeclared, 1 cycle.', $output);

        $data = json_decode($this->graph('json'), true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([['A', 'B']], $data['cycles']);
        $this->assertSame([true, true, false], array_column($data['dependencies'], 'cyclic'));
        $this->assertStringContainsString('linkStyle 0,1 stroke:red', $this->graph('mermaid'));
    }

    public function test_no_modules_a_syntax_error_and_an_unknown_format(): void
    {
        $this->assertStringContainsString('No modules found', $this->graph());
        $this->graph('svg', 2);

        $this->module('Billing', [], ['Broken.php' => '<?php class {']);
        $this->assertStringContainsString('Broken.php', $this->graph(expected: 1));
    }
}
