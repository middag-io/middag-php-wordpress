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

/**
 * Records what the fixture products do during a boot.
 *
 * @internal
 */
final class BootRecorder
{
    /** @var list<string> */
    public static array $events = [];

    /** @var array<string, null|bool|string> */
    public static array $atBuild = [];

    public static function reset(): void
    {
        self::$events = [];
        self::$atBuild = [];
    }
}
