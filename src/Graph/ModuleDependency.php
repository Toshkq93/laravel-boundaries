<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Graph;

/**
 * A link from one module to another: declared in $dependsOn, found in the
 * code, or both.
 */
final class ModuleDependency
{
    /**
     * @param  bool  $declared  whether $to is in $dependsOn of $from
     * @param  bool  $exists  whether there is a module $to
     * @param  bool  $cyclic  whether the link is part of a cycle
     * @param  array<string, list<string>>  $via  entry of the public API of $to (Contracts) => classes used
     * @param  list<string>  $internal  internal classes of $to that $from uses
     */
    public function __construct(
        public readonly string $from,
        public readonly string $to,
        public readonly bool $declared,
        public readonly bool $exists,
        public readonly bool $cyclic,
        public readonly array $via,
        public readonly array $internal,
    ) {}

    public function status(): DependencyStatus
    {
        return match (true) {
            ! $this->exists => DependencyStatus::Missing,
            ! $this->declared => DependencyStatus::Undeclared,
            $this->via === [] && $this->internal === [] => DependencyStatus::Unused,
            default => DependencyStatus::Ok,
        };
    }

    /**
     * @return array{from: string, to: string, status: string, cyclic: bool, via: object, internal: list<string>}
     */
    public function toArray(): array
    {
        return [
            'from' => $this->from,
            'to' => $this->to,
            'status' => $this->status()->value,
            'cyclic' => $this->cyclic,
            'via' => (object) $this->via, // {} rather than [] when empty
            'internal' => $this->internal,
        ];
    }
}
