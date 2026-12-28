<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Runtime;

use LogicException;
use Middag\Framework\Kernel\Bootstrap\BootIsolateFailurePolicy;
use Middag\Framework\Kernel\Bootstrap\BootRethrowFailurePolicy;
use Middag\Framework\Kernel\ContainerFactory;
use Middag\Framework\Kernel\Contract\BootFailurePolicyInterface;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Kernel\Contract\ModuleInterface;
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Psr\Container\ContainerInterface;
use Psr\Log\LoggerInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Throwable;

/**
 * Runs the plugin's modules at boot step 6 (WP-011, "Boot sequence").
 *
 * The cold build composes the modules through the framework's
 * {@see ModuleLoader} (build step 5): each extension, then each `build()`,
 * and the loader writes the enabled classes, in dependency order, to the
 * container parameter `middag.modules`. This service receives that list, so
 * a boot from the dumped container builds nothing and runs the same modules
 * in the same order. {@see run()} calls every module's `register()` with the
 * plugin's container, then every module's `boot()`, both in that order.
 *
 * Build step 5 then removes, with {@see removeLeftOut()}, the discovered
 * definitions a module left out owns (the framework's standalone runtime does
 * the same): the module's own classes never compile, so a class that needs a
 * service only the module's extension defines does not fail the boot.
 *
 * Build step 5 also writes every discovered module class, enabled or not, to
 * {@see self::DISCOVERED_PARAMETER}. The hook classes any of them lists in
 * `HOOKS` are skipped by {@see WpHookRegisters}: an enabled module runs its
 * own at `boot()`, and the hooks of a module left out (not enabled, or
 * depending on a module that is not) never run.
 *
 * A module that throws, a dependency cycle or a missing dependency is a boot
 * failure: the base kernel's failed-boot boundary catches it.
 *
 * @internal
 */
final readonly class WpModules
{
    /**
     * The container parameter build step 5 writes: every module class
     * discovery found, enabled or not (class names only, never a site value).
     */
    public const string DISCOVERED_PARAMETER = 'middag.modules.discovered';

    /**
     * @param list<class-string<AbstractModule>> $modules    the enabled modules in dependency order, as the loader wrote them
     * @param list<class-string<AbstractModule>> $discovered every module discovery found, enabled or not
     */
    public function __construct(
        private array $modules,
        private array $discovered = [],
    ) {}

    /**
     * The module classes a plugin's discovery registered: every concrete
     * {@see AbstractModule} among the definitions, sorted by class name so the
     * loader's ties do not depend on the order of the file system.
     *
     * @param iterable<null|string> $classes the classes of the discovered definitions
     *
     * @return list<class-string<AbstractModule>>
     */
    public static function discovered(iterable $classes): array
    {
        $modules = [];

        foreach ($classes as $class) {
            if ($class === null || !class_exists($class) || !is_subclass_of($class, AbstractModule::class)) {
                continue;
            }

            if ((new ReflectionClass($class))->isAbstract()) {
                continue;
            }

            $modules[$class] = $class;
        }

        ksort($modules);

        return array_values($modules);
    }

    /**
     * Each module's `register()`, then each module's `boot()`, in dependency
     * order, under the failure policy of the framework: a module that fails
     * stops the plugin, unless the policy leaves it out, with the ones that need
     * it. What a module left out had already added to the hooks of WordPress,
     * from the files of its folder, is taken back.
     *
     * @throws LogicException for a class that is not a listed module, a missing dependency or a dependency cycle
     */
    public function run(ContainerInterface $container, BootFailurePolicyInterface $policy = new BootRethrowFailurePolicy()): void
    {
        $hooks = WpHookSnapshot::take();
        $runner = new ContainerFactory(new readonly class($policy, $hooks) implements BootFailurePolicyInterface {
            public function __construct(private BootFailurePolicyInterface $policy, private WpHookSnapshot $hooks) {}

            public function handle(ModuleInterface $module, Throwable $e): void
            {
                $this->policy->handle($module, $e);
                $this->hooks->revert([\dirname((string) (new ReflectionClass($module))->getFileName())]);
            }
        });
        $runner->bootModules($runner->registerModules((new ModuleLoader($this->modules))->modulesOf($this->modules), $container));
    }

    /**
     * What happens when a module fails, unless the plugin registers another
     * {@see BootFailurePolicyInterface}: a module of the plugin stops it, and one
     * of another plugin of the site is left out with a `critical` line.
     */
    public function failurePolicy(LoggerInterface $logger, HostComponentContextInterface $component): BootFailurePolicyInterface
    {
        return new BootIsolateFailurePolicy($logger, $this->ofOthers((string) $component->basePath()));
    }

    /**
     * The modules whose class is of another plugin of the site, by the folder
     * that WordPress knows as a plugin. The classes of this plugin, and of its
     * libraries wherever Composer put them, are its own.
     *
     * @param string $pluginPath the folder of this plugin, or a file of it
     *
     * @return list<class-string<AbstractModule>>
     */
    public function ofOthers(string $pluginPath): array
    {
        $own = self::pluginOf($pluginPath);

        return array_values(array_filter($this->modules, static function (string $module) use ($own): bool {
            $plugin = self::pluginOf((string) (new ReflectionClass($module))->getFileName());

            return $plugin !== null && $plugin !== $own;
        }));
    }

    /**
     * The hook registers every discovered module lists in its `HOOKS`
     * constant, enabled or not, so {@see WpHookRegisters} skips them: an
     * enabled module runs its own at `boot()`, and a module left out runs
     * none.
     *
     * @return list<string>
     */
    public function hookRegisters(): array
    {
        return self::hooksOf(array_values(array_unique([...$this->modules, ...$this->discovered])));
    }

    /**
     * Build step 5: remove each discovered definition a module left out owns,
     * and each alias to it.
     *
     * A class belongs to the module with the deepest namespace that contains
     * it. A namespace that a left-out module shares with an enabled one stays:
     * the classes there cannot be told apart, so only the hook registers the
     * left-out module lists in `HOOKS` are removed. A hook register an enabled
     * module lists is never removed.
     *
     * @param array<string, null|string>         $discovered discovered definition id => class
     * @param list<class-string<AbstractModule>> $modules    every discovered module
     * @param list<class-string<AbstractModule>> $enabled    the modules the loader enabled
     *
     * @return list<string> the ids removed
     */
    public static function removeLeftOut(ContainerBuilder $builder, array $discovered, array $modules, array $enabled): array
    {
        $isEnabled = array_fill_keys($enabled, true);
        $leftOut = array_values(array_filter($modules, static fn (string $module): bool => !isset($isEnabled[$module])));

        if ($leftOut === []) {
            return [];
        }

        // Namespace => true when every module of it is left out.
        $namespaces = [];

        foreach ($modules as $module) {
            $namespace = self::namespaceOf($module);
            $namespaces[$namespace] = ($namespaces[$namespace] ?? true) && !isset($isEnabled[$module]);
        }

        $kept = array_fill_keys(self::hooksOf($enabled), true);
        $listed = array_fill_keys(self::hooksOf($leftOut), true);
        $removed = [];

        foreach (array_keys($discovered) as $id) {
            $class = $builder->hasDefinition($id) ? $builder->getDefinition($id)->getClass() : null;

            if ($class === null || isset($kept[$class])) {
                continue;
            }

            $owner = self::ownerOf($class, array_keys($namespaces));

            if (isset($listed[$class]) || ($owner !== null && $namespaces[$owner])) {
                $builder->removeDefinition($id);
                $removed[$id] = true;
            }
        }

        foreach ($builder->getAliases() as $alias => $target) {
            if (isset($removed[(string) $target])) {
                $builder->removeAlias($alias);
            }
        }

        return array_keys($removed);
    }

    /**
     * The folder, or the lone file, of the plugin that has a path; null when it
     * is of no plugin. WordPress answers the path as it was, without the first
     * slash, for a file outside its folders of plugins.
     */
    private static function pluginOf(string $file): ?string
    {
        $name = plugin_basename($file);

        return $name === '' || $name === trim(wp_normalize_path($file), '/') ? null : explode('/', $name, 2)[0];
    }

    /**
     * The hook registers the given modules list in their `HOOKS` constant.
     *
     * @param list<string> $modules
     *
     * @return list<string>
     */
    private static function hooksOf(array $modules): array
    {
        $hooks = [];

        foreach ($modules as $class) {
            $listed = class_exists($class) ? (new ReflectionClass($class))->getConstant('HOOKS') : [];

            foreach (\is_array($listed) ? $listed : [] as $hook) {
                if (\is_string($hook)) {
                    $hooks[$hook] = $hook;
                }
            }
        }

        return array_values($hooks);
    }

    /**
     * The deepest of the namespaces that contains the class, or null.
     *
     * @param list<string> $namespaces each with its trailing separator
     */
    private static function ownerOf(string $class, array $namespaces): ?string
    {
        $owner = null;

        foreach ($namespaces as $namespace) {
            if ($namespace !== '' && str_starts_with($class, $namespace) && \strlen($namespace) > \strlen($owner ?? '')) {
                $owner = $namespace;
            }
        }

        return $owner;
    }

    /**
     * The namespace of a class with its trailing separator.
     */
    private static function namespaceOf(string $class): string
    {
        $position = strrpos($class, '\\');

        return $position === false ? '' : substr($class, 0, $position + 1);
    }
}
