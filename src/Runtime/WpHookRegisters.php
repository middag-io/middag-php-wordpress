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

use Middag\Framework\Kernel\Container\KernelPasses;
use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

/**
 * Registers every hook class the product's discovery found.
 *
 * A class that adds WordPress actions and filters implements the framework's
 * {@see HookRegisterInterface}. Discovery makes it a service, autoconfiguration
 * tags it `middag.hook_register`, and boot step 6 calls {@see register()},
 * which calls each instance's `register()` with the product's hook manager. A
 * class outside the discovered resources is never registered, and no file
 * name decides. A class a discovered module lists in its `HOOKS` constant is
 * skipped here ({@see WpModules}): an enabled module runs it at `boot()`, so
 * it registers once, and the hooks of a module that is not enabled never run.
 *
 * @internal
 */
final readonly class WpHookRegisters
{
    /**
     * @param iterable<HookRegisterInterface> $hooks
     */
    public function __construct(
        #[AutowireIterator(KernelPasses::HOOK_REGISTER_TAG)]
        private iterable $hooks,
        private HookManagerInterface $manager,
    ) {}

    /**
     * @param list<string> $skip the hook classes the discovered modules list in HOOKS
     */
    public function register(array $skip = []): void
    {
        foreach ($this->hooks as $hook) {
            if (\in_array($hook::class, $skip, true)) {
                continue;
            }

            $hook->register($this->manager);
        }
    }
}
