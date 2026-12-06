<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Owned\Zeta;

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleRecorder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * A hook class of the ZetaModule namespace that HOOKS does not list. It
 * needs `zeta.client`, which only the extension of the disabled ZetaModule
 * defines.
 *
 * @internal
 */
final readonly class ZetaExtraHooks implements HookRegisterInterface
{
    public function __construct(
        #[Autowire(service: 'zeta.client')]
        private ZetaClient $client,
    ) {}

    public function register(HookManagerInterface $hooks): void
    {
        ModuleRecorder::$events[] = 'hooks:' . $this->client->name() . '-extra';
    }
}
