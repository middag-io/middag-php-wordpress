<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets;

use Middag\Framework\Kernel\Module\AbstractModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleRecorder;
use Psr\Container\ContainerInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;

/**
 * A module that records its build(), register() and boot() by name.
 *
 * @internal
 */
abstract class RecordingModule extends AbstractModule
{
    public function build(ContainerBuilder $container): void
    {
        ModuleRecorder::$events[] = 'build:' . $this->getName();
    }

    public function register(ContainerInterface $container): void
    {
        parent::register($container);
        ModuleRecorder::$events[] = 'register:' . $this->getName();
    }

    public function boot(): void
    {
        ModuleRecorder::$events[] = 'boot:' . $this->getName();
        parent::boot();
    }
}
