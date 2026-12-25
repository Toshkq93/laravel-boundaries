<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Modules;

use Toshkq93\Boundaries\ModuleServiceProvider;

/**
 * A module found in the modules directory.
 */
final class Module
{
    public function __construct(
        public readonly string $name,
        public readonly string $namespace,
        public readonly string $path,
        public readonly ?ModuleServiceProvider $provider,
    ) {}

    /**
     * Class name of the module's service provider by convention
     * (Modules\Billing\Providers\BillingServiceProvider).
     */
    public function providerClass(): string
    {
        return self::providerClassFor($this->namespace, $this->name);
    }

    public static function providerClassFor(string $namespace, string $name): string
    {
        return $namespace.'\\Providers\\'.$name.'ServiceProvider';
    }

    /**
     * Modules this module declares in `$dependsOn` of its provider.
     *
     * @return list<string>
     */
    public function dependsOn(): array
    {
        return $this->provider?->dependsOn() ?? [];
    }

    /**
     * Whether other modules may use a class of this module.
     *
     * @param  list<string>  $default  public folders of modules that do not set their own
     */
    public function exposes(string $class, array $default): bool
    {
        return $this->publicEntry($class, $default) !== null;
    }

    /**
     * Entry of the public API that covers a class of this module (Contracts,
     * Services/Open, Facades/Billing), or null when the class is internal.
     *
     * @param  list<string>  $default  public folders of modules that do not set their own
     */
    public function publicEntry(string $class, array $default): ?string
    {
        $relative = substr($class, strlen($this->namespace) + 1);

        foreach ($this->provider?->publicApi() ?? $default as $public) {
            $public = trim(str_replace('/', '\\', $public), '\\');

            if ($public !== '' && ($relative === $public || str_starts_with($relative, $public.'\\'))) {
                return str_replace('\\', '/', $public);
            }
        }

        return null;
    }
}
