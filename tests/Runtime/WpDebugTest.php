<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime;

use FilesystemIterator;
use Middag\WordPress\Runtime\WpDebug;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\PreserveGlobalState;
use PHPUnit\Framework\Attributes\RunInSeparateProcess;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

/**
 * Constants cannot be redefined, so every case that reads them runs in its own process.
 *
 * @internal
 */
#[CoversClass(WpDebug::class)]
final class WpDebugTest extends TestCase
{
    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function enabledOnlyForBooleanTrue(): void
    {
        define('WP_DEBUG', true);

        self::assertTrue(WpDebug::fromConstants()->enabled);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    #[DataProvider('notBooleanTrue')]
    public function enabledOnlyForBooleanTrueRefusesOtherValues(mixed $value): void
    {
        define('WP_DEBUG', $value);

        $debug = WpDebug::fromConstants();

        self::assertFalse($debug->enabled);
        self::assertFalse($debug->displayEnabled);
    }

    /**
     * @return iterable<string, array{0: mixed}>
     */
    public static function notBooleanTrue(): iterable
    {
        yield 'false' => [false];

        yield 'int one' => [1];

        yield 'string true' => ['true'];

        yield 'string one' => ['1'];

        yield 'null' => [null];
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function enabledOnlyForBooleanTrueRefusesAnUndefinedConstant(): void
    {
        self::assertFalse(\defined('WP_DEBUG'));
        self::assertFalse(WpDebug::fromConstants()->enabled);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function displayAloneNeverEnables(): void
    {
        define('WP_DEBUG', false);
        define('WP_DEBUG_DISPLAY', true);
        ini_set('display_errors', '1');

        $debug = WpDebug::fromConstants();

        self::assertFalse($debug->enabled);
        self::assertFalse($debug->displayEnabled);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function displayFollowsTheConstantWhenDebugIsOn(): void
    {
        define('WP_DEBUG', true);
        define('WP_DEBUG_DISPLAY', false);
        ini_set('display_errors', '1');

        $debug = WpDebug::fromConstants();

        self::assertTrue($debug->enabled);
        self::assertFalse($debug->displayEnabled);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function displayTrueConstantEnablesDisplay(): void
    {
        define('WP_DEBUG', true);
        define('WP_DEBUG_DISPLAY', true);
        ini_set('display_errors', '0');

        self::assertTrue(WpDebug::fromConstants()->displayEnabled);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function nullDisplayFollowsTheIni(): void
    {
        define('WP_DEBUG', true);
        define('WP_DEBUG_DISPLAY', null);

        ini_set('display_errors', '1');
        self::assertTrue(WpDebug::fromConstants()->displayEnabled);

        ini_set('display_errors', '0');
        self::assertFalse(WpDebug::fromConstants()->displayEnabled);

        ini_set('display_errors', '');
        self::assertFalse(WpDebug::fromConstants()->displayEnabled);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function fromConstantsReadsWpDebugOnly(): void
    {
        // A non-boolean display constant is not a switch, and the environment constants are ignored.
        define('WP_DEBUG', true);
        define('WP_DEBUG_DISPLAY', 'yes');
        define('WP_ENVIRONMENT_TYPE', 'development');

        $debug = WpDebug::fromConstants();

        self::assertTrue($debug->enabled);
        self::assertFalse($debug->displayEnabled);
    }

    #[Test]
    #[RunInSeparateProcess]
    #[PreserveGlobalState(false)]
    public function environmentTypeIsNotADebugSwitch(): void
    {
        define('WP_ENVIRONMENT_TYPE', 'local');
        define('WP_DEVELOPMENT_MODE', 'all');

        if (!\function_exists('wp_get_environment_type')) {
            eval('function wp_get_environment_type(): string { throw new \LogicException("environment type must not be read for debug"); }');
        }

        $debug = WpDebug::fromConstants();

        self::assertFalse($debug->enabled);
        self::assertFalse($debug->displayEnabled);
    }

    #[Test]
    public function displayIsNeverOnWithoutDebug(): void
    {
        $debug = new WpDebug(false, true);

        self::assertFalse($debug->enabled);
        self::assertFalse($debug->displayEnabled);
        self::assertTrue((new WpDebug(true, true))->displayEnabled);
    }

    #[Test]
    public function noOtherClassReadsWpDebugConstant(): void
    {
        $root = \dirname(__DIR__, 2) . '/src';
        $offenders = [];

        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        /** @var SplFileInfo $file */
        foreach ($files as $file) {
            if ($file->getExtension() !== 'php' || $file->getRealPath() === realpath($root . '/Runtime/WpDebug.php')) {
                continue;
            }

            foreach (token_get_all((string) file_get_contents($file->getPathname())) as $token) {
                if (\is_array($token) && \in_array($token[0], [T_STRING, T_CONSTANT_ENCAPSED_STRING], true)
                    && str_contains($token[1], 'WP_DEBUG')) {
                    $offenders[] = $file->getPathname() . ':' . $token[2];
                }
            }
        }

        self::assertSame([], $offenders);
    }

    #[Test]
    public function wpDebugSourceNeverReadsTheEnvironmentType(): void
    {
        $code = '';

        foreach (token_get_all((string) file_get_contents(\dirname(__DIR__, 2) . '/src/Runtime/WpDebug.php')) as $token) {
            if (\is_array($token) && !\in_array($token[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                $code .= $token[1];
            }
        }

        self::assertStringNotContainsString('environment_type', $code);
        self::assertStringNotContainsString('ENVIRONMENT_TYPE', $code);
    }
}
