<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

/**
 * A name in the signature of a class: the type of a property, a parameter or
 * a return value, a parent class or an interface.
 */
final class SignatureReference
{
    /**
     * @param  string  $owner  class the signature belongs to
     * @param  string  $subject  start of the message: "InvoicePaid::$invoice exposes", "InvoicePaid extends"
     * @param  string  $class  class named in the signature
     */
    public function __construct(
        public readonly string $owner,
        public readonly string $subject,
        public readonly string $class,
        public readonly int $line,
    ) {}
}
