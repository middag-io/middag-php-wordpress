<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Closure;
use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\WordPress\Runtime\WpProductOptions;
use Middag\WordPress\Support\HookSupport;
use Middag\WordPress\Support\ShortcodeSupport;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A product that fails at a chosen boot step. Its hook class, a module-like
 * direct registration and wire() each add hooks from this plugin's directory
 * before the failure, and a test can run code from "another plugin" during
 * the boot.
 *
 * @internal
 */
final class FaultyKernel extends FixtureProductKernel
{
    public const string OPTIONS = 'options';

    public const string BUILD = 'build';

    public const string HOOK_CLASSES = 'hook-classes';

    public const string WIRE = 'wire';

    public static string $failAt = self::WIRE;

    /** @var null|Closure(): void code of another plugin run during wire() */
    public static ?Closure $duringWire = null;

    public static int $boots = 0;

    protected static function product(): WpProductOptions
    {
        if (self::$failAt === self::OPTIONS) {
            return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'Not Valid', tablePrefix: 'faulty_');
        }

        return new WpProductOptions(pluginFile: self::PLUGIN_FILE, componentName: 'faulty', tablePrefix: 'faulty_');
    }

    protected static function services(ContainerBuilder $builder): void
    {
        ++self::$boots;

        if (self::$failAt === self::BUILD) {
            throw new RuntimeException('build failed at /srv/www/secret/path.php');
        }

        $builder->register(FaultyHooks::class, FaultyHooks::class)->addTag(KernelPasses::HOOK_REGISTER_TAG);
    }

    protected function wire(): void
    {
        // A module calling the hook functions directly, outside wire()'s helpers.
        HookSupport::addFilter('the_content', [new FaultyHooks(), 'filter'], 20);
        ShortcodeSupport::add('faulty_direct', static fn (): string => 'direct');
        ShortcodeSupport::add('shared_tag', 'Middag\WordPress\Tests\Runtime\Fixture\faulty_shortcode');

        $this->on('init', static function (): void {}, 7);
        $this->shortcode('faulty_tag', static fn (): string => 'faulty');

        if (self::$duringWire instanceof Closure) {
            (self::$duringWire)();
        }

        if (self::$failAt === self::WIRE) {
            throw new RuntimeException('wire failed at /srv/www/secret/path.php');
        }
    }
}

/**
 * @internal
 */
function faulty_shortcode(): string
{
    return 'faulty';
}
