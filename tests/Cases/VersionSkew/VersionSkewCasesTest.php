<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\VersionSkew;

use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class VersionSkewCasesTest extends WordPressTestCase
{
    protected static function set(): string
    {
        return 'version-skew';
    }

    protected static function elsewhere(): array
    {
        // Only the browser knows that a file is missing.
        return ['k08' => [2, 3]];
    }

    protected static function known(): array
    {
        return self::ofTheFramework('k09');
    }

    protected function adapter(array $suite, array $case, string $path): VersionSkewAdapter
    {
        return new VersionSkewAdapter();
    }
}
