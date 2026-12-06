<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture\ModuleSets\Ordered;

use Middag\Framework\Kernel\Contract\HookManagerInterface;
use Middag\Framework\Kernel\Contract\HookRegisterInterface;
use Middag\WordPress\Tests\Runtime\Fixture\ModuleRecorder;
use Symfony\Component\DependencyInjection\Attribute\Autowire;

/**
 * The hook class of the disabled DeltaModule: it never registers. It shares
 * its namespace with enabled modules and needs `delta.client`, which only
 * DeltaModule's extension defines.
 *
 * @internal
 */
final readonly class DeltaHooks implements HookRegisterInterface
{
    public function __construct(
        #[Autowire(service: 'delta.client')]
        private DeltaClient $client,
    ) {}

    public function register(HookManagerInterface $hooks): void
    {
        ModuleRecorder::$events[] = 'hooks:' . $this->client->name();
    }
}
