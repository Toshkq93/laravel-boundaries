<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Graph;

final class ModuleGraph
{
    /**
     * @param  list<string>  $modules  by name
     * @param  list<ModuleDependency>  $dependencies  by module, then by the module it is linked to
     * @param  list<non-empty-list<string>>  $cycles  [A, B] is A -> B -> A
     */
    public function __construct(
        public readonly array $modules,
        public readonly array $dependencies,
        public readonly array $cycles,
    ) {}

    /**
     * @return list<ModuleDependency>
     */
    public function dependenciesOf(string $module): array
    {
        return array_values(array_filter(
            $this->dependencies,
            fn (ModuleDependency $dependency): bool => $dependency->from === $module,
        ));
    }

    public function count(DependencyStatus $status): int
    {
        return count(array_filter(
            $this->dependencies,
            fn (ModuleDependency $dependency): bool => $dependency->status() === $status,
        ));
    }
}
