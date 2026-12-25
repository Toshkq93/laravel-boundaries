<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

/**
 * Names used in a PHP file.
 */
final class FileReferences
{
    /**
     * @param  array<string, int>  $names  fully qualified name => line of its first use, by line
     * @param  list<SignatureReference>  $signatures  names in the signatures of the classes the file declares
     */
    public function __construct(
        public readonly array $names,
        public readonly array $signatures,
    ) {}
}
