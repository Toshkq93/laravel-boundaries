<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

use Toshkq93\Boundaries\Modules\Module;

/**
 * Use of a class (or function, or constant) of another module.
 */
final class ModuleReference
{
    /**
     * @param  Module  $module  module the class belongs to
     * @param  string|null  $public  entry of its public API that covers the class (Contracts); null when internal
     */
    public function __construct(
        public readonly Module $module,
        public readonly string $class,
        public readonly ?string $public,
        public readonly int $line,
    ) {}
}
