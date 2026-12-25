<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Console;

use Illuminate\Console\Command;
use Illuminate\Support\Str;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Toshkq93\Boundaries\Checking\CycleFinder;
use Toshkq93\Boundaries\Graph\DependencyStatus;
use Toshkq93\Boundaries\Graph\GraphBuilder;
use Toshkq93\Boundaries\Graph\ModuleDependency;
use Toshkq93\Boundaries\Graph\ModuleGraph;
use Toshkq93\Boundaries\Modules\ModuleRegistry;

#[AsCommand(name: 'modules:graph')]
class ModulesGraphCommand extends Command
{
    protected $signature = 'modules:graph
        {--format=text : Output format: text, mermaid, dot (Graphviz) or json}';

    protected $description = 'Show how the modules depend on each other and through what: contracts, events, data';

    public function handle(GraphBuilder $builder, ModuleRegistry $modules): int
    {
        $format = $this->option('format');

        if (! in_array($format, ['text', 'mermaid', 'dot', 'json'], true)) {
            $this->components->error('Unknown --format. Use text, mermaid, dot or json.');

            return self::INVALID;
        }

        try {
            $graph = $builder->build();
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        if ($format === 'text') {
            $this->text($graph, $modules);

            return self::SUCCESS;
        }

        $this->output->writeln(match ($format) {
            'mermaid' => $this->mermaid($graph),
            'dot' => $this->dot($graph),
            'json' => $this->json($graph),
        }, OutputInterface::OUTPUT_RAW);

        return self::SUCCESS;
    }

    private function text(ModuleGraph $graph, ModuleRegistry $modules): void
    {
        if ($graph->modules === []) {
            $this->components->info('No modules found. Create one with: php artisan make:module Billing');

            return;
        }

        foreach ($graph->modules as $module) {
            $this->newLine();
            $this->line("  <options=bold>{$module}</>");
            $dependencies = $graph->dependenciesOf($module);

            if ($dependencies === []) {
                $this->line('    <fg=gray>no dependencies</>');
            }

            foreach ($dependencies as $dependency) {
                $marks = array_filter([
                    match ($dependency->status()) {
                        DependencyStatus::Ok => '',
                        DependencyStatus::Unused => '<fg=yellow>unused: no class of it is used</>',
                        DependencyStatus::Undeclared => '<fg=red>undeclared: not in $dependsOn</>',
                        DependencyStatus::Missing => '<fg=red>missing: no such module</>',
                    },
                    $dependency->cyclic ? '<fg=red>in a cycle</>' : '',
                ]);

                $this->line('    -> '.OutputFormatter::escape($dependency->to).($marks === [] ? '' : '  '.implode(', ', $marks)));

                $root = $modules->namespace($dependency->to).'\\';

                foreach ($dependency->via as $entry => $classes) {
                    $folder = $root.str_replace('/', '\\', $entry).'\\';
                    $names = array_map(fn (string $class): string => Str::after($class, str_starts_with($class, $folder) ? $folder : $root), $classes);
                    $this->line('         '.OutputFormatter::escape($entry.': '.implode(', ', $names)));
                }

                if ($dependency->internal !== []) {
                    $names = array_map(fn (string $class): string => Str::after($class, $root), $dependency->internal);
                    $this->line('         <fg=red>internal</>: '.OutputFormatter::escape(implode(', ', $names)));
                }
            }
        }

        if ($graph->cycles !== []) {
            $this->newLine();
            $this->line('  <options=bold>Cycles</>');

            foreach ($graph->cycles as $cycle) {
                $this->line('    <fg=red>'.OutputFormatter::escape(CycleFinder::format($cycle)).'</>');
            }
        }

        $this->newLine();
        $this->line('  '.$this->summary($graph));
        $this->newLine();
    }

    private function summary(ModuleGraph $graph): string
    {
        $parts = [
            $this->count(count($graph->modules), 'module'),
            $this->count(count($graph->dependencies), 'dependency'),
        ];

        foreach ([DependencyStatus::Unused, DependencyStatus::Undeclared, DependencyStatus::Missing] as $status) {
            if (($count = $graph->count($status)) > 0) {
                $parts[] = "{$count} {$status->value}";
            }
        }

        if ($graph->cycles !== []) {
            $parts[] = $this->count(count($graph->cycles), 'cycle');
        }

        return implode(', ', $parts).'.';
    }

    private function count(int $count, string $noun): string
    {
        return $count.' '.Str::plural($noun, $count);
    }

    private function mermaid(ModuleGraph $graph): string
    {
        // Prefixed ids: a bare "end" or "graph" is a keyword.
        $id = fn (string $module): string => 'module_'.preg_replace('/\W/', '_', $module);
        $label = fn (string $text): string => '"'.str_replace('"', '#quot;', $text).'"';

        $lines = ['graph LR'];

        foreach ($this->nodes($graph) as $module) {
            $lines[] = "    {$id($module)}[{$label($module)}]";
        }

        $red = [];

        foreach ($graph->dependencies as $i => $dependency) {
            $text = $this->edgeLabel($dependency);
            $arrow = $dependency->status() === DependencyStatus::Unused ? '-.->' : '-->';
            $lines[] = "    {$id($dependency->from)} {$arrow}".($text === '' ? '' : "|{$label($text)}|")." {$id($dependency->to)}";

            if ($this->isProblem($dependency)) {
                $red[] = $i;
            }
        }

        if ($red !== []) {
            $lines[] = '    linkStyle '.implode(',', $red).' stroke:red';
        }

        return implode("\n", $lines);
    }

    private function dot(ModuleGraph $graph): string
    {
        $quote = fn (string $text): string => '"'.addcslashes($text, '"\\').'"';

        $lines = ['digraph modules {', '    rankdir=LR;', '    node [shape=box];'];

        foreach ($this->nodes($graph) as $module) {
            $lines[] = '    '.$quote($module).(in_array($module, $graph->modules, true) ? '' : ' [style=dashed]').';';
        }

        foreach ($graph->dependencies as $dependency) {
            $attributes = array_filter([
                ($text = $this->edgeLabel($dependency)) === '' ? '' : 'label='.$quote($text),
                $dependency->status() === DependencyStatus::Unused ? 'style=dashed' : '',
                $this->isProblem($dependency) ? 'color=red' : '',
            ]);

            $lines[] = '    '.$quote($dependency->from).' -> '.$quote($dependency->to)
                .($attributes === [] ? '' : ' ['.implode(', ', $attributes).']').';';
        }

        $lines[] = '}';

        return implode("\n", $lines);
    }

    private function json(ModuleGraph $graph): string
    {
        return (string) json_encode([
            'modules' => $graph->modules,
            'dependencies' => array_map(fn (ModuleDependency $dependency): array => $dependency->toArray(), $graph->dependencies),
            'cycles' => $graph->cycles,
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE);
    }

    /**
     * The modules and the missing ones from $dependsOn.
     *
     * @return list<string>
     */
    private function nodes(ModuleGraph $graph): array
    {
        $targets = array_map(fn (ModuleDependency $dependency): string => $dependency->to, $graph->dependencies);

        return array_values(array_unique([...$graph->modules, ...$targets]));
    }

    /**
     * "Contracts, Events", "undeclared: Contracts, internal", "unused".
     */
    private function edgeLabel(ModuleDependency $dependency): string
    {
        $via = implode(', ', [...array_keys($dependency->via), ...($dependency->internal === [] ? [] : ['internal'])]);
        $status = $dependency->status() === DependencyStatus::Ok ? '' : $dependency->status()->value;

        return implode(': ', array_filter([$status, $via], fn (string $part): bool => $part !== ''));
    }

    private function isProblem(ModuleDependency $dependency): bool
    {
        return $dependency->cyclic
            || $dependency->internal !== []
            || in_array($dependency->status(), [DependencyStatus::Undeclared, DependencyStatus::Missing], true);
    }
}
