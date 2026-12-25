<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Finder\Finder;
use Toshkq93\Boundaries\Modules\Module;
use Toshkq93\Boundaries\Modules\ModuleRegistry;

/**
 * Checks the modules against their rules: a module uses only the modules in
 * its $dependsOn, only their public API, and dependencies form no cycle.
 * With boundaries.check_app, app/ is held to the public API as well.
 */
class BoundaryChecker
{
    /** Stands for the application in Violation::$module. */
    public const APP = 'app';

    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly ModuleRegistry $modules,
        private readonly ReferenceFinder $references,
    ) {}

    /**
     * @return list<Violation> declaration problems first, then by file and line
     */
    public function check(): array
    {
        $violations = [...$this->missingDependencies(), ...$this->cycles()];

        foreach ($this->modules->all() as $module) {
            foreach ($this->files($module->path) as $file) {
                $violations = [...$violations, ...$this->checkFile($module, $file)];
            }
        }

        if ($this->checksApp()) {
            foreach ($this->appFiles() as $file) {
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
    private function checkFile(?Module $module, string $file): array
    {
        $violations = [];
        $relative = $this->relative($file);
        $references = $this->references->find($file);
        asort($references);

        foreach ($references as $class => $line) {
            $used = $this->moduleOf($class);

            if ($used === null || $used->name === $module?->name) {
                continue;
            }

            if ($module !== null && ! in_array($used->name, $module->dependsOn(), true)) {
                $violations[] = new Violation(
                    ViolationType::Undeclared,
                    $module->name,
                    $class,
                    "{$module->name} uses {$class}, but {$used->name} is not in its \$dependsOn.",
                    $relative,
                    $line,
                );
            }

            if (! $used->exposes($class, $this->defaultPublic())) {
                $violations[] = new Violation(
                    ViolationType::Internal,
                    $module->name ?? self::APP,
                    $class,
                    ($module->name ?? 'The application')." uses {$class}, which is internal to {$used->name}.",
                    $relative,
                    $line,
                );
            }
        }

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
     * The shortest cycle through every declared dependency that is part of
     * one. The result does not depend on where the search starts.
     *
     * @return list<Violation>
     */
    private function cycles(): array
    {
        $cycles = [];

        foreach ($this->modules->all() as $module) {
            foreach ($module->dependsOn() as $dependency) {
                $path = $this->shortestPath($dependency, $module->name);

                if ($path === null) {
                    continue;
                }

                // Start at the first module by name: A -> B -> A and B -> A -> B are the same cycle.
                $start = (int) array_search(min($path), $path, true);
                $path = [...array_slice($path, $start), ...array_slice($path, 0, $start)];
                $cycle = implode(' -> ', [...$path, $path[0]]);

                $cycles[$cycle] = new Violation(ViolationType::Cycle, $path[0], $cycle, "Dependency cycle: {$cycle}.");
            }
        }

        ksort($cycles);

        return array_values($cycles);
    }

    /**
     * @return non-empty-list<string>|null modules from $from to $to, both included
     */
    private function shortestPath(string $from, string $to): ?array
    {
        $queue = [[[], $from]];
        $seen = [$from => true];

        while ($queue !== []) {
            [$path, $last] = array_shift($queue);
            $path[] = $last;

            if ($last === $to) {
                return $path;
            }

            foreach ($this->modules->find($last)?->dependsOn() ?? [] as $next) {
                if (! isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = [$path, $next];
                }
            }
        }

        return null;
    }

    private function moduleOf(string $class): ?Module
    {
        $root = $this->modules->namespace().'\\';

        if (! str_starts_with($class, $root)) {
            return null;
        }

        return $this->modules->find(explode('\\', substr($class, strlen($root)), 2)[0]);
    }

    /**
     * Files of app/ without the modules, which may be kept in it (app/Modules).
     *
     * @return list<string>
     */
    private function appFiles(): array
    {
        $path = $this->app->path();

        if (! is_dir($path)) {
            return [];
        }

        $modules = $this->normalize($this->modules->path()).'/';

        return array_values(array_filter(
            $this->files($path),
            fn (string $file): bool => ! str_starts_with($this->normalize($file), $modules),
        ));
    }

    /**
     * @return list<string>
     */
    private function files(string $directory): array
    {
        $finder = (new Finder)
            ->files()
            ->in($directory)
            ->name('*.php')
            ->notName('*.blade.php')
            ->exclude(['vendor', 'node_modules', ...$this->configList('boundaries.exclude')])
            ->sortByName();

        $files = [];

        foreach ($finder as $file) {
            $files[] = $file->getPathname();
        }

        return $files;
    }

    /**
     * @return list<string>
     */
    private function defaultPublic(): array
    {
        return $this->configList('boundaries.public');
    }

    /**
     * @return list<string>
     */
    private function configList(string $key): array
    {
        return array_values(array_filter((array) $this->config->get($key, []), is_string(...)));
    }

    private function relative(string $path): string
    {
        $base = $this->normalize($this->app->basePath()).'/';
        $path = $this->normalize($path);

        return str_starts_with($path, $base) ? substr($path, strlen($base)) : $path;
    }

    private function normalize(string $path): string
    {
        return rtrim(str_replace('\\', '/', $path), '/');
    }
}
