<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Console;

use Illuminate\Console\Command;
use RuntimeException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Output\OutputInterface;
use Toshkq93\Boundaries\Checking\Baseline;
use Toshkq93\Boundaries\Checking\BoundaryChecker;
use Toshkq93\Boundaries\Checking\Violation;
use Toshkq93\Boundaries\Console\Concerns\ShowsRelativePaths;
use Toshkq93\Boundaries\Modules\ModuleRegistry;

#[AsCommand(name: 'modules:check')]
class ModulesCheckCommand extends Command
{
    use ShowsRelativePaths;

    protected $signature = 'modules:check
        {--format=text : Output format: text, json or github (annotations in GitHub Actions)}
        {--generate-baseline : Save the current violations as known; later runs report only new ones}
        {--no-baseline : Report every violation, known ones too}';

    protected $description = 'Check that modules use only declared dependencies and the public API of other modules, and do not expose their internals';

    public function handle(ModuleRegistry $modules, BoundaryChecker $checker, Baseline $baseline): int
    {
        $format = $this->option('format');

        if (! in_array($format, ['text', 'json', 'github'], true)) {
            $this->components->error('Unknown --format. Use text, json or github.');

            return self::INVALID;
        }

        try {
            $violations = $checker->check();

            if ($this->option('generate-baseline')) {
                $baseline->write($violations);
                $this->components->info(sprintf('%s saved to %s.', $this->count(count($violations)), $this->relative($baseline->path())));

                return self::SUCCESS;
            }

            $result = $this->option('no-baseline')
                ? ['new' => $violations, 'known' => [], 'fixed' => 0]
                : $baseline->compare($violations);
        } catch (RuntimeException $e) {
            $this->components->error($e->getMessage());

            return self::FAILURE;
        }

        match ($format) {
            'json' => $this->json($result),
            'github' => $this->github($result['new']),
            default => $this->text($result, count($modules->all()), $checker->checksApp()),
        };

        return $result['new'] === [] ? self::SUCCESS : self::FAILURE;
    }

    /**
     * @param  array{new: list<Violation>, known: list<Violation>, fixed: int}  $result
     */
    private function text(array $result, int $modules, bool $app): void
    {
        $groups = [];

        foreach ($result['new'] as $violation) {
            $groups[$violation->file ?? 'Module dependencies'][] = $violation;
        }

        foreach ($groups as $title => $violations) {
            $this->newLine();
            $this->line('  <options=bold>'.OutputFormatter::escape($title).'</>');

            foreach ($violations as $violation) {
                $this->line(sprintf(
                    '  %s <fg=red>%s</>  %s',
                    str_pad($violation->line === null ? '' : (string) $violation->line, 5, ' ', STR_PAD_LEFT),
                    str_pad($violation->type->value, 18),
                    OutputFormatter::escape($violation->message),
                ));
            }
        }

        if ($groups !== []) {
            $this->newLine();
        }

        $known = $result['known'] === [] ? '' : ' ('.count($result['known']).' known in the baseline)';

        if ($result['new'] === []) {
            $this->components->info("No boundary violations in {$modules} ".($modules === 1 ? 'module' : 'modules').($app ? ' and app/' : '').$known.'.');
        } else {
            $this->components->error($this->count(count($result['new'])).' found'.$known.'.');
        }

        if ($result['fixed'] > 0) {
            $this->components->warn("{$result['fixed']} baseline ".($result['fixed'] === 1 ? 'entry no longer occurs' : 'entries no longer occur').'. Update it: php artisan modules:check --generate-baseline');
        }
    }

    /**
     * @param  array{new: list<Violation>, known: list<Violation>, fixed: int}  $result
     */
    private function json(array $result): void
    {
        $this->output->writeln((string) json_encode([
            'violations' => array_map(fn (Violation $violation): array => $violation->toArray(), $result['new']),
            'baseline' => ['known' => count($result['known']), 'fixed' => $result['fixed']],
        ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE), OutputInterface::OUTPUT_RAW);
    }

    /**
     * @param  list<Violation>  $violations
     */
    private function github(array $violations): void
    {
        foreach ($violations as $violation) {
            $properties = array_filter([
                'file' => $violation->file,
                'line' => $violation->line,
                'title' => 'Module boundary: '.$violation->type->value,
            ], fn (string|int|null $value): bool => $value !== null);

            $pairs = [];

            foreach ($properties as $name => $value) {
                $pairs[] = $name.'='.strtr((string) $value, ['%' => '%25', "\r" => '%0D', "\n" => '%0A', ':' => '%3A', ',' => '%2C']);
            }

            $message = strtr($violation->message, ['%' => '%25', "\r" => '%0D', "\n" => '%0A']);

            $this->output->writeln('::error '.implode(',', $pairs).'::'.$message, OutputInterface::OUTPUT_RAW);
        }
    }

    private function count(int $count): string
    {
        return $count.' boundary '.($count === 1 ? 'violation' : 'violations');
    }
}
