<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Symfony\Component\Finder\Finder;
use Toshkq93\Boundaries\Modules\Module;
use Toshkq93\Boundaries\Modules\ModuleRegistry;

/**
 * Reads the code of the modules and tells which classes of which modules it
 * uses. modules:check and modules:graph are both built on it.
 */
class ModuleScanner
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly ModuleRegistry $modules,
        private readonly ReferenceFinder $references,
    ) {}

    /**
     * @return list<ScannedFile>
     */
    public function module(Module $module): array
    {
        return array_map(fn (string $file): ScannedFile => $this->scan($module, $file), $this->files($module->path));
    }

    /**
     * Files of app/ without the modules, which may be kept in it (app/Modules).
     *
     * @return list<ScannedFile>
     */
    public function application(): array
    {
        $path = $this->app->path();

        if (! is_dir($path)) {
            return [];
        }

        $modules = $this->normalize($this->modules->path()).'/';
        $scanned = [];

        foreach ($this->files($path) as $file) {
            if (! str_starts_with($this->normalize($file), $modules)) {
                $scanned[] = $this->scan(null, $file);
            }
        }

        return $scanned;
    }

    /**
     * @param  Module|null  $module  null for a file of the application
     */
    private function scan(?Module $module, string $file): ScannedFile
    {
        $found = $this->references->find($file);
        $references = [];

        foreach ($found->names as $class => $line) {
            $used = $this->moduleOf($class);

            if ($used !== null && $used->name !== $module?->name) {
                $references[] = new ModuleReference($used, $class, $used->publicEntry($class, $this->defaultPublic()), $line);
            }
        }

        return new ScannedFile(
            $this->relative($file),
            $references,
            $module === null ? [] : $this->leaks($module, $found->signatures),
        );
    }

    /**
     * @param  list<SignatureReference>  $signatures
     * @return list<SignatureReference>
     */
    private function leaks(Module $module, array $signatures): array
    {
        usort($signatures, fn (SignatureReference $a, SignatureReference $b): int => $a->line <=> $b->line);

        $public = $this->defaultPublic();
        $leaks = [];

        foreach ($signatures as $signature) {
            if (! isset($leaks[$signature->class])
                && $this->moduleOf($signature->class)?->name === $module->name
                && $module->exposes($signature->owner, $public)
                && ! $module->exposes($signature->class, $public)) {
                $leaks[$signature->class] = $signature;
            }
        }

        return array_values($leaks);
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
