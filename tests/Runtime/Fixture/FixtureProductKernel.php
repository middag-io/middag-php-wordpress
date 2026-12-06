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

use Middag\Framework\Bus\DependencyInjection\MessengerOptions;
use Middag\WordPress\Runtime\WpKernel;
use stdClass;

/**
 * Shared fixture base: the slots and options a test product does not care about.
 *
 * @internal
 */
abstract class FixtureProductKernel extends WpKernel
{
    public const string PLUGIN_FILE = __DIR__ . '/acme-fixture.php';

    protected static function facadeBase(): string
    {
        return stdClass::class;
    }

    protected static function hookFacade(): string
    {
        return stdClass::class;
    }

    protected static function modelBase(): string
    {
        return stdClass::class;
    }

    protected static function messengerOptions(): MessengerOptions
    {
        return new MessengerOptions();
    }

    protected static function moduleDirectories(): array
    {
        return [];
    }

    protected function wire(): void {}
}
