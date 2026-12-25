<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Testing;

use Illuminate\Container\Container;
use PHPUnit\Framework\Assert;
use Toshkq93\Boundaries\Checking\Baseline;
use Toshkq93\Boundaries\Checking\BoundaryChecker;

/**
 * modules:check as a test assertion, for test cases that boot the application.
 */
trait AssertsModuleBoundaries
{
    /**
     * Fails when a module breaks a boundary. Violations of the baseline are
     * ignored unless $baseline is false.
     */
    protected function assertModuleBoundaries(bool $baseline = true): void
    {
        $container = Container::getInstance();
        $violations = $container->make(BoundaryChecker::class)->check();

        if ($baseline) {
            $violations = $container->make(Baseline::class)->compare($violations)['new'];
        }

        $lines = [];

        foreach ($violations as $violation) {
            $location = $violation->file === null ? '' : " ({$violation->file}:{$violation->line})";
            $lines[] = '- '.$violation->message.$location;
        }

        Assert::assertSame([], $lines, "Module boundaries are broken:\n".implode("\n", $lines));
    }
}
