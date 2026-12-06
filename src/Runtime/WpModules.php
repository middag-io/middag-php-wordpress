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
use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Psr\Container\ContainerInterface;
use ReflectionClass;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * Runs the product's modules at boot step 6 (WP-011, "Boot sequence").
 *
 * The cold build composes the modules through the framework's
 * {@see ModuleLoader} (build step 5): each extension, then each `build()`,
 * and the loader writes the enabled classes, in dependency order, to the
 * container parameter `middag.modules`. This service receives that list, so
 * a boot from the dumped container builds nothing and runs the same modules
 * in the same order. {@see run()} calls every module's `register()` with the
 * product's container, then every module's `boot()`, both in that order.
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
     * The module classes a product's discovery registered: every concrete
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
     * order.
     *
     * @throws LogicException for a class that is not a listed module, a missing dependency or a dependency cycle
     */
    public function run(ContainerInterface $container): void
    {
        $modules = (new ModuleLoader($this->modules))->modulesOf($this->modules);

        foreach ($modules as $module) {
            $module->register($container);
        }

        foreach ($modules as $module) {
            $module->boot();
        }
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
