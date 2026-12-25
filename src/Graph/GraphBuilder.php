<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Graph;

use Toshkq93\Boundaries\Checking\CycleFinder;
use Toshkq93\Boundaries\Checking\ModuleScanner;
use Toshkq93\Boundaries\Modules\Module;
use Toshkq93\Boundaries\Modules\ModuleRegistry;

/**
 * Compares $dependsOn of the modules with what their code uses.
 */
class GraphBuilder
{
    public function __construct(
        private readonly ModuleRegistry $modules,
        private readonly ModuleScanner $scanner,
    ) {}

    public function build(): ModuleGraph
    {
        $modules = $this->modules->all();
        $used = array_map($this->usedBy(...), $modules);
        $links = [];

        foreach ($modules as $name => $module) {
            $links[$name] = array_values(array_unique([...$module->dependsOn(), ...array_map(strval(...), array_keys($used[$name]))]));
            sort($links[$name]);
        }

        // Undeclared links count too: declaring them would close the cycle.
        $cycles = CycleFinder::find($links);
        $cyclic = $this->linksOf($cycles);
        $dependencies = [];

        foreach ($modules as $name => $module) {
            foreach ($links[$name] as $to) {
                $dependencies[] = new ModuleDependency(
                    $name,
                    $to,
                    in_array($to, $module->dependsOn(), true),
                    isset($modules[$to]),
                    isset($cyclic[$name][$to]),
                    $used[$name][$to]['via'] ?? [],
                    $used[$name][$to]['internal'] ?? [],
                );
            }
        }

        return new ModuleGraph(array_keys($modules), $dependencies, $cycles);
    }

    /**
     * @return array<string, array{via: array<string, list<string>>, internal: list<string>}> by module used
     */
    private function usedBy(Module $module): array
    {
        $classes = [];

        foreach ($this->scanner->module($module) as $file) {
            foreach ($file->references as $reference) {
                $classes[$reference->module->name][$reference->class] = $reference->public;
            }
        }

        $used = [];

        foreach ($classes as $name => $entries) {
            ksort($entries);
            $via = $internal = [];

            foreach ($entries as $class => $public) {
                if ($public === null) {
                    $internal[] = $class;
                } else {
                    $via[$public][] = $class;
                }
            }

            ksort($via);
            $used[$name] = ['via' => $via, 'internal' => $internal];
        }

        return $used;
    }

    /**
     * @param  list<non-empty-list<string>>  $cycles
     * @return array<string, array<string, true>> from => to
     */
    private function linksOf(array $cycles): array
    {
        $links = [];

        foreach ($cycles as $cycle) {
            foreach ($cycle as $i => $from) {
                $links[$from][$cycle[$i + 1] ?? $cycle[0]] = true;
            }
        }

        return $links;
    }
}
