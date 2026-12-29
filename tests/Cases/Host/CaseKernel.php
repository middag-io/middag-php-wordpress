<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use Closure;
use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Config\WpConfigResolver;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpPluginOptions;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/** The kernel of the plugin that is made only for the test. {@see Site} says what it is in each case. */
class CaseKernel extends WpKernel
{
    /** @var array<class-string, Plugin> */
    public static array $plugins = [];

    /** For `wire` of {@see Plugin}. */
    public function hook(string $name, Closure $callback, int $priority = 10, int $arguments = 1): void
    {
        $this->on($name, $callback, $priority, $arguments);
    }

    protected static function plugin(): WpPluginOptions
    {
        return self::$plugins[static::class]->options();
    }

    protected static function facadeBase(): string
    {
        return CaseFacade::class;
    }

    protected static function hookFacade(): string
    {
        return CaseHooks::class;
    }

    protected static function modelBase(): string
    {
        return CaseModel::class;
    }

    protected static function messengerOptions(): MessengerOptions
    {
        return self::$plugins[static::class]->messenger;
    }

    protected static function moduleDirectories(): array
    {
        $rows = [];

        foreach (self::$plugins[static::class]->code as $namespace => $folder) {
            $rows[] = [dirname($folder), $namespace, 'sourceDirectory' => basename($folder)];
        }

        return $rows;
    }

    protected static function schemaClasses(): array
    {
        return self::$plugins[static::class]->tables;
    }

    protected static function hostEntries(): array
    {
        return self::$plugins[static::class]->entries;
    }

    protected static function services(ContainerBuilder $builder): void
    {
        $name = str_replace('-', '_', self::$plugins[static::class]->name);
        $builder->register(ConfigResolverInterface::class, WpConfigResolver::class)->setArguments([strtoupper($name) . '_', "{$name}_"]);
        $services = self::$plugins[static::class]->services;
        if ($services !== null) {
            $services($builder);
        }
    }

    protected function wire(): void
    {
        $wire = self::$plugins[static::class]->wire;
        if ($wire !== null) {
            $wire($this);
        }
    }
}
