<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests\Feature;

use Illuminate\Support\Facades\Artisan;
use PHPUnit\Framework\AssertionFailedError;
use Toshkq93\Boundaries\Testing\AssertsModuleBoundaries;
use Toshkq93\Boundaries\Tests\CreatesModules;
use Toshkq93\Boundaries\Tests\TestCase;

class AssertsModuleBoundariesTest extends TestCase
{
    use AssertsModuleBoundaries;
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

    public function test_passes_without_violations(): void
    {
        $this->module('Billing');

        $this->assertModuleBoundaries();
    }

    public function test_fails_with_the_violations_unless_they_are_in_the_baseline(): void
    {
        $this->module('Catalog');
        $this->module('Billing', ['Catalog'], ['Code.php' => "<?php\nnew \\Modules\\Catalog\\Models\\Product;\n"]);

        $this->assertStringContainsString('(modules/Billing/Code.php:2)', (string) $this->failure());

        Artisan::call('modules:check', ['--generate-baseline' => true]);

        $this->assertNull($this->failure());
        $this->assertNotNull($this->failure(baseline: false));
    }

    private function failure(bool $baseline = true): ?string
    {
        try {
            $this->assertModuleBoundaries($baseline);
        } catch (AssertionFailedError $e) {
            return $e->getMessage();
        }

        return null;
    }
}
