<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use Middag\Framework\Shared\Util\Environment;
use Middag\WordPress\Tests\Runtime\Fixture\UndeclaredCapabilityKernel;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use Throwable;

/**
 * A route that requires a key outside the map of the plugin: the boot fails
 * where the plugin is written, before WordPress calls a hook of the plugin, and
 * only the page is refused on a site that people use.
 *
 * @internal
 */
final class UndeclaredCapabilityBootTest extends TestCase
{
    protected function setUp(): void
    {
        UndeclaredCapabilityKernel::resetAll();
        $GLOBALS['__wp_test_actions'] = [];
        $GLOBALS['__wp_test_options'] = ['home' => 'https://site.test', 'siteurl' => 'https://site.test'];
        UndeclaredCapabilityKernel::$wired = false;
    }

    protected function tearDown(): void
    {
        UndeclaredCapabilityKernel::resetAll();
        unset($GLOBALS['__wp_test_environment_type'], $GLOBALS['__wp_test_actions'], $GLOBALS['__wp_test_options']);
        Environment::reset();
    }

    #[Test]
    #[DataProvider('environments')]
    public function theBootFailsOnlyWhereThePluginIsWritten(string $environment, bool $fails): void
    {
        $GLOBALS['__wp_test_environment_type'] = $environment;
        $failure = null;

        try {
            UndeclaredCapabilityKernel::init();
            UndeclaredCapabilityKernel::container();
        } catch (Throwable $throwable) {
            $failure = ($throwable->getPrevious() ?? $throwable)->getMessage();
        }

        self::assertSame(!$fails, UndeclaredCapabilityKernel::$wired);

        if ($fails) {
            self::assertStringContainsString('A capability that a route requires is not declared', (string) $failure);
        } else {
            self::assertNull($failure);
        }
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function environments(): iterable
    {
        yield 'local' => ['local', true];

        yield 'development' => ['development', true];

        yield 'staging' => ['staging', false];

        yield 'production' => ['production', false];
    }
}
