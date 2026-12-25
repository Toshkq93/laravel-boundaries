<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

enum ViolationType: string
{
    /** A class outside the public API of another module is used. */
    case Internal = 'internal';

    /** A module is used that is not in $dependsOn. */
    case Undeclared = 'undeclared';

    /** $dependsOn names a module that does not exist. */
    case MissingDependency = 'missing-dependency';

    /** Modules depend on each other in a circle. */
    case Cycle = 'cycle';
}
