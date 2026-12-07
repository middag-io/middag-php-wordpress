<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Kernel\Conformance\HookfileLoaderConformanceTestCase;
use Middag\Framework\Kernel\Contract\HookfileLoaderInterface;
use Middag\WordPress\Runtime\Loader\WpHookfileLoader;
use PHPUnit\Framework\Attributes\CoversClass;
use Psr\Log\NullLogger;

/**
 * The factory points the loader's path filter at $directory: the filter
 * returns every PHP file of it. The content and theme sources are switched off.
 *
 * @internal
 */
#[CoversClass(WpHookfileLoader::class)]
final class WpHookfileLoaderConformanceTest extends HookfileLoaderConformanceTestCase
{
    private const string FILTER = 'fixture_hookfiles';

    protected function setUp(): void
    {
        $GLOBALS['__middag_test_wp_filters'] = [];
    }

    protected function tearDown(): void
    {
        $GLOBALS['__middag_test_wp_filters'] = [];
    }

    protected function createLoader(string $directory): HookfileLoaderInterface
    {
        $GLOBALS['__middag_test_wp_filters'][self::FILTER] = static fn (array $paths): array => array_merge($paths, glob($directory . '/*.php') ?: []);

        return new WpHookfileLoader(new NullLogger(), filterName: self::FILTER, contentDir: '', activeTheme: '');
    }
}
