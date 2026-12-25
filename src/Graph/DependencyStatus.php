<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Graph;

enum DependencyStatus: string
{
    /** Declared in $dependsOn and used. */
    case Ok = 'ok';

    /** Declared in $dependsOn, but no class of the module is used. */
    case Unused = 'unused';

    /** Used, but not in $dependsOn. */
    case Undeclared = 'undeclared';

    /** Declared in $dependsOn, but there is no such module. */
    case Missing = 'missing';
}
