<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use LogicException;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Module\ModuleLoader;
use Middag\WordPress\Exception\KernelBootException;
use Middag\WordPress\Runtime\WpHookRegisters;
use Middag\WordPress\Runtime\WpHookSnapshot;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Runtime\WpModules;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleRecorder;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\AlphaModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\BetaModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\DeltaHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\DeltaModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\EpsilonHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\EpsilonModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\FreeHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\GammaHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered\GammaModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Eta\EtaHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Eta\EtaModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\OwnedFreeHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Zeta\ZetaExtraHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Zeta\ZetaHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Zeta\ZetaModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Shared\Dropped\DroppedModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Shared\Dropped\SharedHooks;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Shared\Kept\KeptModule;
use Middag\WordPress\Tests\Runtime\Fixture\ModulesKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Dumper\PhpDumper;

/**
 * WP-011, "Boot sequence" step 6 and "Build order" step 5: the modules that
 * discovery finds are composed by the framework's module loader and run
 * `register()` then `boot()` in dependency order; a cycle, a missing
 * dependency or a failing module is a boot failure.
 *
 * @internal
 */
#[CoversClass(WpModules::class)]
#[CoversClass(WpHookRegisters::class)]
#[CoversClass(WpKernel::class)]
final class WpModulesTest extends TestCase
{
    private string $log = '';

    private false|string $originalLog = false;

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['wp_filter'] = [];
        ModuleRecorder::reset();
        ModulesKernel::$set = ModulesKernel::ORDERED;
        WpKernel::resetAll();

        $log = tempnam(sys_get_temp_dir(), 'wpm');
        self::assertIsString($log);
        $this->log = $log;
        $this->originalLog = ini_set('error_log', $log);
    }

    protected function tearDown(): void
    {
        ini_set('error_log', (string) $this->originalLog);
        @unlink($this->log);
        WpKernel::resetAll();
        ModuleRecorder::reset();
        ModulesKernel::$set = ModulesKernel::ORDERED;
        unset($GLOBALS['__wp_test_actions'], $GLOBALS['wp_filter']);
    }

    #[Test]
    public function registerThenBootInDependencyOrder(): void
    {
        ModulesKernel::init();

        ModulesKernel::container();

        // Discovery lists alpha, beta, delta, epsilon, gamma; alpha needs
        // beta and gamma needs alpha; delta is disabled and epsilon needs
        // delta: neither runs, and neither do their hooks.
        self::assertSame([
            'build:beta', 'build:alpha', 'build:gamma',
            'register:beta', 'register:alpha', 'register:gamma',
            'boot:beta', 'boot:alpha', 'boot:gamma', 'hooks:gamma',
            'hooks:free',
        ], ModuleRecorder::$events);
    }

    #[Test]
    public function theEnabledOrderIsWhatTheDumpCarries(): void
    {
        ModulesKernel::init();
        $container = ModulesKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        $order = [BetaModule::class, AlphaModule::class, GammaModule::class];
        self::assertSame($order, $container->getParameter(ModuleLoader::ENABLED_PARAMETER));

        // A warm boot builds nothing: the dumped container hands WpModules
        // the same list, and it runs the same modules in the same order.
        $class = 'WpModulesTestDump_' . bin2hex(random_bytes(4));
        $code = (new PhpDumper($container))->dump(['class' => $class]);
        self::assertIsString($code);
        eval(substr($code, \strlen('<?php')));

        $dumped = new $class();
        self::assertInstanceOf(ContainerInterface::class, $dumped);
        $dumped->set(WpKernel::class, new class {});
        self::assertSame($order, $dumped->getParameter(ModuleLoader::ENABLED_PARAMETER));

        ModuleRecorder::reset();
        $modules = $dumped->get(WpModules::class);
        self::assertInstanceOf(WpModules::class, $modules);
        $modules->run($dumped);

        self::assertSame(['register:beta', 'register:alpha', 'register:gamma', 'boot:beta', 'boot:alpha', 'boot:gamma', 'hooks:gamma'], ModuleRecorder::$events);
    }

    #[Test]
    public function aModuleHookClassRegistersOnce(): void
    {
        ModulesKernel::init();

        self::assertSame(1, \count(array_keys(ModuleRecorder::$events, 'hooks:gamma', true)));
        self::assertSame(1, \count(array_keys(ModuleRecorder::$events, 'hooks:free', true)));
    }

    #[Test]
    public function theHooksOfAModuleLeftOutNeverRegister(): void
    {
        ModulesKernel::init();
        $container = ModulesKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        self::assertNotContains('hooks:delta', ModuleRecorder::$events, 'A disabled module brings no hook.');
        self::assertNotContains('hooks:epsilon', ModuleRecorder::$events, 'A module whose dependency is disabled brings no hook.');
        self::assertSame(
            [AlphaModule::class, BetaModule::class, DeltaModule::class, EpsilonModule::class, GammaModule::class],
            $container->getParameter(WpModules::DISCOVERED_PARAMETER),
        );

        // The dumped container carries the same list: a warm boot skips them too.
        $class = 'WpModulesTestDump_' . bin2hex(random_bytes(4));
        $code = (new PhpDumper($container))->dump(['class' => $class]);
        self::assertIsString($code);
        eval(substr($code, \strlen('<?php')));

        $dumped = new $class();
        self::assertInstanceOf(ContainerInterface::class, $dumped);
        $dumped->set(WpKernel::class, new class {});
        $modules = $dumped->get(WpModules::class);
        self::assertInstanceOf(WpModules::class, $modules);
        $hookRegisters = $dumped->get(WpHookRegisters::class);
        self::assertInstanceOf(WpHookRegisters::class, $hookRegisters);

        ModuleRecorder::reset();
        $modules->run($dumped);
        $hookRegisters->register($modules->hookRegisters());

        self::assertSame(['register:beta', 'register:alpha', 'register:gamma', 'boot:beta', 'boot:alpha', 'boot:gamma', 'hooks:gamma', 'hooks:free'], ModuleRecorder::$events);
    }

    #[Test]
    public function aDisabledModuleWhoseHookNeedsItsExtensionStillBoots(): void
    {
        // DeltaHooks shares its namespace with enabled modules and needs
        // `delta.client`, which only the disabled DeltaModule's extension
        // defines: it stays out of the compile, so the product boots.
        ModulesKernel::init();
        $container = ModulesKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        self::assertFalse($container->has(DeltaHooks::class));
        self::assertFalse($container->has('delta.client'));
        self::assertContains('hooks:gamma', ModuleRecorder::$events);
    }

    #[Test]
    public function theClassesOfADisabledModuleNamespaceStayOutOfTheCompile(): void
    {
        ModulesKernel::$set = ModulesKernel::OWNED;

        ModulesKernel::init();
        $container = ModulesKernel::container();
        self::assertInstanceOf(ContainerBuilder::class, $container);

        // ZetaHooks (in HOOKS) and ZetaExtraHooks (not in HOOKS) both need
        // the service only the disabled ZetaModule's extension defines.
        self::assertSame(['build:eta', 'register:eta', 'boot:eta', 'hooks:eta', 'hooks:owned-free'], ModuleRecorder::$events);
        self::assertFalse($container->has(ZetaHooks::class));
        self::assertFalse($container->has(ZetaExtraHooks::class));
        self::assertTrue($container->has(EtaHooks::class));
        self::assertSame([EtaModule::class], $container->getParameter(ModuleLoader::ENABLED_PARAMETER));
    }

    #[Test]
    public function aModuleOwnsTheDeepestNamespaceAndASharedOneOnlyKeepsItsListedHooksOut(): void
    {
        $builder = new ContainerBuilder();
        $discovered = [
            'zeta.hooks' => ZetaHooks::class,
            'eta.hooks' => EtaHooks::class,
            'owned.free' => OwnedFreeHooks::class,
            'delta.hooks' => DeltaHooks::class,
            'free.hooks' => FreeHooks::class,
            'no.class' => null,
        ];

        foreach ($discovered as $id => $class) {
            $builder->register($id, $class);
        }

        $builder->setAlias('zeta.alias', 'zeta.hooks');
        $builder->setAlias('eta.alias', 'eta.hooks');

        $removed = WpModules::removeLeftOut(
            $builder,
            $discovered,
            [EtaModule::class, ZetaModule::class, AlphaModule::class, DeltaModule::class],
            [EtaModule::class, AlphaModule::class],
        );

        self::assertSame(['zeta.hooks', 'delta.hooks'], $removed);
        self::assertFalse($builder->hasAlias('zeta.alias'));
        self::assertTrue($builder->hasAlias('eta.alias'));
        self::assertTrue($builder->hasDefinition('free.hooks'), 'A namespace an enabled module shares keeps its unlisted classes.');
        self::assertTrue($builder->hasDefinition('owned.free'));
        self::assertTrue($builder->hasDefinition('no.class'));
    }

    #[Test]
    public function theHooksOfADiscoveredModuleThatIsNotEnabledAreSkipped(): void
    {
        // Delta is discovered but not enabled: its HOOKS reach the skip list
        // through the discovered list alone.
        $modules = new WpModules([GammaModule::class], [DeltaModule::class, EpsilonModule::class, GammaModule::class]);

        self::assertSame([GammaHooks::class, DeltaHooks::class, EpsilonHooks::class], $modules->hookRegisters());

        $manager = $this->createStub(HookManagerInterface::class);
        $hookRegisters = new WpHookRegisters([new GammaHooks(), new FreeHooks(), new EpsilonHooks()], $manager);
        $hookRegisters->register($modules->hookRegisters());
        self::assertSame(['hooks:free'], ModuleRecorder::$events);
    }

    #[Test]
    public function theDiscoveredModulesAreSortedByClassName(): void
    {
        $sorted = [AlphaModule::class, BetaModule::class, DeltaModule::class, GammaModule::class];

        self::assertSame($sorted, WpModules::discovered([GammaModule::class, DeltaModule::class, null, AlphaModule::class, FreeHooks::class, BetaModule::class, AlphaModule::class]));
        self::assertSame($sorted, WpModules::discovered(array_reverse($sorted)));
    }

    #[Test]
    public function aHookAnEnabledModuleListsIsNeverRemoved(): void
    {
        // SharedHooks lives in the namespace of the disabled DroppedModule,
        // which lists it, and the enabled KeptModule lists it too.
        $builder = new ContainerBuilder();
        $builder->register('shared.hooks', SharedHooks::class);

        $removed = WpModules::removeLeftOut($builder, ['shared.hooks' => SharedHooks::class], [DroppedModule::class, KeptModule::class], [KeptModule::class]);

        self::assertSame([], $removed);
        self::assertTrue($builder->hasDefinition('shared.hooks'));
    }

    #[Test]
    public function aDependencyCycleFailsTheBoot(): void
    {
        ModulesKernel::$set = ModulesKernel::CYCLE;

        $failure = $this->failedBoot();

        self::assertInstanceOf(LogicException::class, $failure->getPrevious());
        self::assertStringContainsString('dependency cycle', $failure->getPrevious()->getMessage());
        self::assertSame([], ModuleRecorder::$events);
        self::assertStringContainsString('failed to boot', (string) file_get_contents($this->log));
    }

    #[Test]
    public function aMissingDependencyFailsTheBoot(): void
    {
        ModulesKernel::$set = ModulesKernel::MISSING;

        $failure = $this->failedBoot();

        self::assertInstanceOf(LogicException::class, $failure->getPrevious());
        self::assertStringContainsString('"absent"', $failure->getPrevious()->getMessage());
        self::assertSame([], ModuleRecorder::$events);
    }

    #[Test]
    public function aFailingModuleFailsTheBootAndLeavesNoHook(): void
    {
        ModulesKernel::$set = ModulesKernel::THROWING;

        $failure = $this->failedBoot();

        self::assertInstanceOf(RuntimeException::class, $failure->getPrevious());
        self::assertSame(['build:throwing', 'register:throwing', 'boot:throwing'], ModuleRecorder::$events);

        foreach ($GLOBALS['wp_filter'] as $wpHook) {
            foreach ($wpHook->callbacks as $callbacks) {
                foreach ($callbacks as $entry) {
                    $file = WpHookSnapshot::fileOf($entry['function']);
                    self::assertFalse($file !== null && WpHookSnapshot::isUnder($file, \dirname(ModulesKernel::PLUGIN_FILE)), "The failed boot removes the module's hook.");
                }
            }
        }
    }

    #[Test]
    public function aClassThatIsNotAModuleIsRefused(): void
    {
        $this->expectException(LogicException::class);

        (new WpModules(['Not\A\Module']))->run(new ContainerBuilder());
    }

    private function failedBoot(): KernelBootException
    {
        ModulesKernel::init();

        try {
            ModulesKernel::container();
        } catch (KernelBootException $kernelBootException) {
            return $kernelBootException;
        }

        self::fail('The boot must fail.');
    }
}
