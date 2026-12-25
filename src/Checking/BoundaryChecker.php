<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

use Illuminate\Contracts\Config\Repository as Config;
use Toshkq93\Boundaries\Modules\Module;
use Toshkq93\Boundaries\Modules\ModuleRegistry;

/**
 * Checks the modules against their rules: a module uses only the modules in
 * its $dependsOn, only their public API, its own public API does not expose
 * its internals, and dependencies form no cycle. With boundaries.check_app,
 * app/ is held to the public API as well.
 */
class BoundaryChecker
{
    /** Stands for the application in Violation::$module. */
    public const APP = 'app';

    public function __construct(
        private readonly Config $config,
        private readonly ModuleRegistry $modules,
        private readonly ModuleScanner $scanner,
    ) {}

    /**
     * @return list<Violation> declaration problems first, then by file and line
     */
    public function check(): array
    {
        $violations = [...$this->missingDependencies(), ...$this->cycles()];

        foreach ($this->modules->all() as $module) {
            foreach ($this->scanner->module($module) as $file) {
                $violations = [...$violations, ...$this->checkFile($module, $file)];
            }
        }

        if ($this->checksApp()) {
            foreach ($this->scanner->application() as $file) {
                $violations = [...$violations, ...$this->checkFile(null, $file)];
            }
        }

        return $violations;
    }

    /** Whether app/ is checked too (boundaries.check_app). */
    public function checksApp(): bool
    {
        return $this->config->get('boundaries.check_app') === true;
    }

    /**
     * @param  Module|null  $module  null for a file of the application
     * @return list<Violation>
     */
    private function checkFile(?Module $module, ScannedFile $file): array
    {
        $violations = [];

        foreach ($file->references as $reference) {
            $used = $reference->module->name;

            if ($module !== null && ! in_array($used, $module->dependsOn(), true)) {
                $violations[] = new Violation(
                    ViolationType::Undeclared,
                    $module->name,
                    $reference->class,
                    "{$module->name} uses {$reference->class}, but {$used} is not in its \$dependsOn.",
                    $file->path,
                    $reference->line,
                );
            }

            if ($reference->public === null) {
                $violations[] = new Violation(
                    ViolationType::Internal,
                    $module->name ?? self::APP,
                    $reference->class,
                    ($module->name ?? 'The application')." uses {$reference->class}, which is internal to {$used}.",
                    $file->path,
                    $reference->line,
                );
            }
        }

        if ($module !== null && $this->config->get('boundaries.check_leaks', true) !== false) {
            foreach ($file->leaks as $leak) {
                $violations[] = new Violation(
                    ViolationType::Leak,
                    $module->name,
                    $leak->class,
                    "{$leak->subject} {$leak->class}, which is internal to {$module->name}.",
                    $file->path,
                    $leak->line,
                );
            }
        }

        usort($violations, fn (Violation $a, Violation $b): int => $a->line <=> $b->line);

        return $violations;
    }

    /**
     * @return list<Violation>
     */
    private function missingDependencies(): array
    {
        $violations = [];

        foreach ($this->modules->all() as $module) {
            foreach ($module->dependsOn() as $dependency) {
                if ($this->modules->find($dependency) === null) {
                    $violations[] = new Violation(
                        ViolationType::MissingDependency,
                        $module->name,
                        $dependency,
                        "{$module->name} depends on {$dependency}, which does not exist.",
                    );
                }
            }
        }

        return $violations;
    }

    /**
     * @return list<Violation>
     */
    private function cycles(): array
    {
        $links = array_map(fn (Module $module): array => $module->dependsOn(), $this->modules->all());

        return array_map(function (array $cycle): Violation {
            $path = CycleFinder::format($cycle);

            return new Violation(ViolationType::Cycle, $cycle[0], $path, "Dependency cycle: {$path}.");
        }, CycleFinder::find($links));
    }
}
