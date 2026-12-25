<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

/**
 * Finds the shortest cycle through every link that is part of one. The result
 * does not depend on where the search starts.
 */
final class CycleFinder
{
    /**
     * @param  array<string, list<string>>  $links  module => modules it is linked to
     * @return list<non-empty-list<string>> modules of each cycle, from the first one by name: [A, B] is A -> B -> A
     */
    public static function find(array $links): array
    {
        $cycles = [];

        foreach ($links as $module => $targets) {
            foreach ($targets as $target) {
                $path = self::shortestPath($links, $target, (string) $module);

                if ($path === null) {
                    continue;
                }

                // A -> B -> A and B -> A -> B are the same cycle.
                $first = min($path);

                while ($path[0] !== $first) {
                    $path[] = array_shift($path);
                }

                $cycles[self::format($path)] = $path;
            }
        }

        ksort($cycles);

        return array_values($cycles);
    }

    /**
     * @param  non-empty-list<string>  $cycle
     */
    public static function format(array $cycle): string
    {
        return implode(' -> ', [...$cycle, $cycle[0]]);
    }

    /**
     * @param  array<string, list<string>>  $links
     * @return non-empty-list<string>|null modules from $from to $to, both included
     */
    private static function shortestPath(array $links, string $from, string $to): ?array
    {
        $queue = [[[], $from]];
        $seen = [$from => true];

        while ($queue !== []) {
            [$path, $last] = array_shift($queue);
            $path[] = $last;

            if ($last === $to) {
                return $path;
            }

            foreach ($links[$last] ?? [] as $next) {
                if (! isset($seen[$next])) {
                    $seen[$next] = true;
                    $queue[] = [$path, $next];
                }
            }
        }

        return null;
    }
}
