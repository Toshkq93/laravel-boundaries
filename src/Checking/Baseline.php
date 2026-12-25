<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

use Illuminate\Contracts\Config\Repository as Config;
use Illuminate\Contracts\Foundation\Application;
use Illuminate\Filesystem\Filesystem;
use JsonException;
use RuntimeException;

/**
 * Known violations, kept in a JSON file in the repository. They do not fail
 * the check, so it can be turned on in an application that already has some.
 */
class Baseline
{
    public function __construct(
        private readonly Application $app,
        private readonly Config $config,
        private readonly Filesystem $files,
    ) {}

    public function path(): string
    {
        $path = $this->config->get('boundaries.baseline');
        $path = is_string($path) && $path !== '' ? $path : 'modules-baseline.json';

        return preg_match('/^([\/\\\\]|[A-Za-z]:[\/\\\\])/', $path) === 1 ? $path : $this->app->basePath($path);
    }

    /**
     * @param  list<Violation>  $violations
     * @return array{new: list<Violation>, known: list<Violation>, fixed: int} fixed: entries that no longer occur
     */
    public function compare(array $violations): array
    {
        $entries = $this->keys();
        $new = $known = $found = [];

        foreach ($violations as $violation) {
            if (isset($entries[$violation->key()])) {
                $known[] = $violation;
                $found[$violation->key()] = true;
            } else {
                $new[] = $violation;
            }
        }

        return ['new' => $new, 'known' => $known, 'fixed' => count($entries) - count($found)];
    }

    /**
     * @param  list<Violation>  $violations
     */
    public function write(array $violations): void
    {
        $entries = [];

        foreach ($violations as $violation) {
            $entries[$violation->key()] = [
                'type' => $violation->type->value,
                'module' => $violation->module,
                'target' => $violation->target,
                'file' => $violation->file,
            ];
        }

        ksort($entries);

        $json = json_encode(
            ['violations' => array_values($entries)],
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR,
        );

        if ($this->files->put($this->path(), $json."\n") === false) {
            throw new RuntimeException("Cannot write the baseline {$this->path()}.");
        }
    }

    /**
     * @return array<string, true>
     */
    private function keys(): array
    {
        if (! $this->files->exists($this->path())) {
            return [];
        }

        try {
            $data = json_decode($this->files->get($this->path()), true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new RuntimeException("The baseline {$this->path()} is not valid JSON: {$e->getMessage()}", previous: $e);
        }

        if (! is_array($data) || ! is_array($data['violations'] ?? null)) {
            throw new RuntimeException("The baseline {$this->path()} has no \"violations\" list.");
        }

        $keys = [];

        foreach ($data['violations'] as $entry) {
            $entry = is_array($entry) ? $entry : [];
            $parts = array_map(
                fn (string $field): string => is_string($entry[$field] ?? null) ? $entry[$field] : '',
                ['type', 'module', 'target', 'file'],
            );
            $keys[implode('|', $parts)] = true;
        }

        return $keys;
    }
}
