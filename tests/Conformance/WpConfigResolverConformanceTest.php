<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Conformance;

use Middag\Framework\Kernel\Conformance\ConfigResolverConformanceTestCase;
use Middag\Framework\Kernel\Contract\ConfigResolverInterface;
use Middag\WordPress\Config\WpConfigResolver;

/**
 * seed() writes the option the resolver reads: the option prefix, then the
 * lowercase key, then the entity slug after an underscore.
 *
 * @internal
 */
final class WpConfigResolverConformanceTest extends ConfigResolverConformanceTestCase
{
    private const string OPTION_PREFIX = 'fixture_';

    private ?string $variable = null;

    protected function setUp(): void
    {
        $GLOBALS['__wp_test_options'] = [];
    }

    protected function tearDown(): void
    {
        if ($this->variable !== null) {
            putenv($this->variable);
            unset($_ENV[$this->variable]);
        }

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

    /**
     * A variable of the server answers before the option of the screen.
     */
    protected function createResolverWithTwoSources(string $key, string $winner, string $loser): ConfigResolverInterface
    {
        $this->variable = 'FIXTURE_' . strtoupper($key);
        putenv($this->variable . '=' . $winner);
        $this->seed($key, null, $loser);

        return $this->createResolver();
    }

    /**
     * The server fixes the general value, and the screen has the one of the entity.
     */
    protected function createResolverWithAFixedGeneralValue(string $key, string $entitySlug, string $general, string $own): ConfigResolverInterface
    {
        $this->variable = 'FIXTURE_' . strtoupper($key);
        putenv($this->variable . '=' . $general);
        $this->seed($key, $entitySlug, $own);

        return $this->createResolver();
    }
}
