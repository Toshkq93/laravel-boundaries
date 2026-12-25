<?php

declare(strict_types=1);

namespace Toshkq93\Boundaries\Tests;

use Illuminate\Filesystem\Filesystem;
use Toshkq93\Boundaries\Modules\ModuleRegistry;

/**
 * Writes modules into a temporary application. Every test gets its own root
 * namespace, because the provider classes stay loaded.
 */
trait CreatesModules
{
    private string $root;

    private string $rootNamespace;

    protected function setUpApplicationRoot(): void
    {
        $id = bin2hex(random_bytes(6));

        $this->root = sys_get_temp_dir().'/boundaries-'.$id;
        $this->rootNamespace = 'App'.$id.'\\Modules';
        (new Filesystem)->ensureDirectoryExists($this->root.'/modules');

        $this->app->setBasePath($this->root);
        config()->set('boundaries.path', 'modules');
        config()->set('boundaries.namespace', $this->rootNamespace);
        $this->app->make(ModuleRegistry::class)->flush();
    }

    protected function tearDownApplicationRoot(): void
    {
        (new Filesystem)->deleteDirectory($this->root);
    }

    /**
     * @param  list<string>  $dependsOn
     * @param  array<string, string>  $files  path in the module => code; "Modules\" stands for the root namespace
     * @param  list<string>|null  $public
     */
    protected function module(string $name, array $dependsOn = [], array $files = [], ?array $public = null): void
    {
        $provider = "<?php\nnamespace Modules\\{$name}\\Providers;\n"
            ."class {$name}ServiceProvider extends \\Toshkq93\\Boundaries\\ModuleServiceProvider\n{\n"
            .'    protected array $dependsOn = '.var_export($dependsOn, true).";\n"
            .'    protected ?array $public = '.var_export($public, true).";\n}\n";

        $path = "Providers/{$name}ServiceProvider.php";

        foreach ([$path => $provider, ...$files] as $file => $code) {
            $this->write("modules/{$name}/{$file}", $code);
        }

        require $this->root."/modules/{$name}/{$path}";
        $this->app->make(ModuleRegistry::class)->flush();
    }

    protected function write(string $file, string $code): void
    {
        (new Filesystem)->ensureDirectoryExists(dirname($this->root.'/'.$file));
        file_put_contents($this->root.'/'.$file, str_replace('Modules\\', $this->rootNamespace.'\\', $code));
    }

    /** Output or message with the root namespace shown as "Modules". */
    protected function readable(string $text): string
    {
        return str_replace($this->rootNamespace, 'Modules', $text);
    }
}
