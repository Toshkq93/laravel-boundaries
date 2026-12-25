<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use Toshkq93\Boundaries\Tests\CreatesModules;
use Toshkq93\Boundaries\Tests\TestCase;

class ModulesCheckCommandTest extends TestCase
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
     * @param  array<string, mixed>  $options
     * @return array{int, string}
     */
    private function check(array $options = []): array
    {
        $code = Artisan::call('modules:check', $options);

        return [$code, $this->readable(Artisan::output())];
    }

    private function brokenModules(): void
    {
        $this->module('Catalog');
        $this->module('Billing', ['Catalog'], ['Code.php' => "<?php\nnew \\Modules\\Catalog\\Models\\Product;\n"]);
    }

    public function test_passes_without_violations(): void
    {
        $this->module('Billing');

        [$code, $output] = $this->check();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('No boundary violations in 1 module.', $output);
    }

    public function test_fails_and_shows_violations(): void
    {
        $this->brokenModules();

        [$code, $output] = $this->check();

        $this->assertSame(1, $code);
        $this->assertStringContainsString('modules/Billing/Code.php', $output);
        $this->assertMatchesRegularExpression('/ 2 internal\s+Billing uses Modules\\\\Catalog\\\\Models\\\\Product/', $output);
        $this->assertStringContainsString('1 boundary violation found.', $output);
    }

    public function test_json_output(): void
    {
        $this->brokenModules();

        $code = Artisan::call('modules:check', ['--format' => 'json']);
        $data = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(1, $code);
        $this->assertSame('internal', $data['violations'][0]['type']);
        $this->assertSame('modules/Billing/Code.php', $data['violations'][0]['file']);
        $this->assertSame(2, $data['violations'][0]['line']);
        $this->assertSame(['known' => 0, 'fixed' => 0], $data['baseline']);
    }

    public function test_github_output(): void
    {
        $this->brokenModules();
        $this->module('Orders', ['Ghost']);

        [$code, $output] = $this->check(['--format' => 'github']);

        $this->assertSame(1, $code);
        $this->assertStringContainsString('::error title=Module boundary%3A missing-dependency::Orders depends on Ghost', $output);
        $this->assertStringContainsString(
            '::error file=modules/Billing/Code.php,line=2,title=Module boundary%3A internal::Billing uses Modules\Catalog\Models\Product',
            $output,
        );
    }

    public function test_violations_of_the_application(): void
    {
        config()->set('boundaries.check_app', true);
        $this->module('Catalog');
        $this->assertStringContainsString('No boundary violations in 1 module and app/.', $this->check()[1]);

        $this->write('app/Shop.php', "<?php\nnew \\Modules\\Catalog\\Models\\Product;\n");

        [$code, $output] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('The application uses Modules\Catalog\Models\Product, which is internal to Catalog.', $output);

        $this->check(['--generate-baseline' => true]);
        $this->assertSame(0, $this->check()[0]);
    }

    public function test_baseline_hides_known_violations_but_not_new_ones(): void
    {
        $this->brokenModules();

        [$code, $output] = $this->check(['--generate-baseline' => true]);
        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 boundary violation saved to modules-baseline.json', $output);

        [$code, $output] = $this->check();
        $this->assertSame(0, $code);
        $this->assertStringContainsString('(1 known in the baseline)', $output);

        // Moving the line keeps the violation known; another class is new.
        $this->write('modules/Billing/Code.php', "<?php\n\n\nnew \\Modules\\Catalog\\Models\\Product;\nnew \\Modules\\Catalog\\Models\\Price;\n");
        [$code, $output] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Models\Price', $output);
        $this->assertStringNotContainsString('Models\Product', $output);

        [$code, $output] = $this->check(['--no-baseline' => true]);
        $this->assertSame(1, $code);
        $this->assertStringContainsString('Models\Product', $output);
    }

    public function test_leaks_are_shown_and_kept_in_the_baseline(): void
    {
        $code = "<?php\nnamespace Modules\\Billing\\Events;\nclass Paid { public function __construct(public \\Modules\\Billing\\Models\\Invoice \$invoice) {} }\n";
        $this->module('Billing', [], ['Events/Paid.php' => $code]);

        [$status, $output] = $this->check();
        $this->assertSame(1, $status);
        $this->assertMatchesRegularExpression('/ 3 leak\s+Paid::\$invoice exposes Modules\\\\Billing\\\\Models\\\\Invoice, which is internal to Billing\./', $output);

        $this->check(['--generate-baseline' => true]);
        $this->assertSame(0, $this->check()[0]);
        $this->assertSame(1, $this->check(['--no-baseline' => true])[0]);
    }

    public function test_fixed_baseline_entries_are_pointed_out(): void
    {
        $this->brokenModules();
        $this->check(['--generate-baseline' => true]);
        $this->write('modules/Billing/Code.php', "<?php\n");

        [$code, $output] = $this->check();

        $this->assertSame(0, $code);
        $this->assertStringContainsString('1 baseline entry no longer occurs', $output);
    }

    public function test_a_broken_baseline_and_an_unknown_format_are_errors(): void
    {
        $this->module('Billing');
        $this->write('modules-baseline.json', '{oops');

        [$code, $output] = $this->check();
        $this->assertSame(1, $code);
        $this->assertStringContainsString('not valid JSON', $output);

        $this->assertSame(2, $this->check(['--format' => 'xml'])[0]);
    }
}
