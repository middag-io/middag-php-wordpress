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

use Middag\Framework\Kernel\Conformance\ConfigResolverConformanceTestCase;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Config\WpConfigResolver;
use PHPUnit\Framework\Attributes\CoversClass;

/**
 * seed() writes the option the resolver reads: the option prefix, then the
 * lowercase key, then the entity slug after an underscore.
 *
 * @internal
 */
#[CoversClass(WpConfigResolver::class)]
final class WpConfigResolverConformanceTest extends ConfigResolverConformanceTestCase
{
    private const string OPTION_PREFIX = 'fixture_';

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_options'] = [];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_options'], $GLOBALS['__wp_test_option_autoload']);
    }

    protected function createResolver(): ConfigResolverInterface
    {
        return new WpConfigResolver('FIXTURE_', self::OPTION_PREFIX);
    }

    protected function seed(string $key, ?string $entitySlug, string $value): void
    {
        $name = self::OPTION_PREFIX . strtolower($entitySlug === null ? $key : $key . '_' . $entitySlug);

        update_option($name, $value);
    }
}
