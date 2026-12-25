<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Checking;

final class Violation
{
    /**
     * @param  string  $module  module that breaks the rule, or "app" for the application (boundaries.check_app)
     * @param  string  $target  class used or exposed, missing module, or the cycle ("Billing -> Catalog -> Billing")
     * @param  string|null  $file  relative to the application root; null when the violation is in $dependsOn
     */
    public function __construct(
        public readonly ViolationType $type,
        public readonly string $module,
        public readonly string $target,
        public readonly string $message,
        public readonly ?string $file = null,
        public readonly ?int $line = null,
    ) {}

    /**
     * Identity in the baseline. Has no line, so that edits elsewhere in the
     * file do not bring a known violation back.
     */
    public function key(): string
    {
        return implode('|', [$this->type->value, $this->module, $this->target, $this->file ?? '']);
    }

    /**
     * @return array{type: string, module: string, target: string, message: string, file: string|null, line: int|null}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type->value,
            'module' => $this->module,
            'target' => $this->target,
            'message' => $this->message,
            'file' => $this->file,
            'line' => $this->line,
        ];
    }
}
