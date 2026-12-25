<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

/**
 * What a file of a module (or of the application) has to do with the modules.
 */
final class ScannedFile
{
    /**
     * @param  string  $path  relative to the application root
     * @param  list<ModuleReference>  $references  uses of other modules, one per class, by line
     * @param  list<SignatureReference>  $leaks  internal classes of the module in its own public API, one per class, by line
     */
    public function __construct(
        public readonly string $path,
        public readonly array $references,
        public readonly array $leaks,
    ) {}
}
