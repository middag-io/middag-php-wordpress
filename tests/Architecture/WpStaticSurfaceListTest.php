<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Architecture;

use FilesystemIterator;
use Middag\WordPress\Http\WpRequestId;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\AcmeKernel;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionProperty;

/**
 * Architecture guard: the adapter's static state is a closed list.
 *
 * A static property is process-wide state shared by every plugin of the
 * request. The only static points of `src/` are the closed list of
 * {@see WpKernel} below, each keyed by plugin and reset by
 * {@see WpKernel::resetAll()}. A static point anywhere else, or one added to
 * WpKernel without joining the list, fails this test.
 *
 * @internal
 */
final class WpStaticSurfaceListTest extends TestCase
{
    /** A static property (any visibility, optional type) or a function-level static variable. */
    private const string STATIC_DECLARATION = '/^\s*(?:(?:public|protected|private|readonly|final)\s+)*static\s+(?:\??[\w\\\|]+\s+)?\$(\w+)/m';

    private const array CLOSED_LIST = [
        WpRequestId::class . '::$id',
        WpKernel::class . '::$kernels',
        WpKernel::class . '::$serving',
        WpKernel::class . '::$mainHandled',
        WpKernel::class . '::$shutdownGuard',
        WpKernel::class . '::$uninstalling',
    ];

    #[Test]
    public function theStaticPointsAreTheClosedList(): void
    {
        $found = [];

        // Read the sources, not the loaded classes: a static property and a
        // function-level static variable are both process-wide state.
        foreach ($this->sourceFiles() as $fqcn => $path) {
            preg_match_all(self::STATIC_DECLARATION, (string) file_get_contents($path), $matches);

            foreach ($matches[1] as $name) {
                $found[] = $fqcn . '::$' . $name;
            }
        }

        sort($found);
        $expected = self::CLOSED_LIST;
        sort($expected);

        self::assertSame($expected, $found, 'The static points of src/ are a closed list; inject an instance dependency instead.');
    }

    #[Test]
    public function resetAllClearsEveryPoint(): void
    {
        $GLOBALS['__wp_test_actions'] = [];
        $initial = [];

        foreach (self::CLOSED_LIST as $point) {
            $property = new ReflectionProperty(...explode('::$', $point));
            $initial[$point] = [$property, $property->getDefaultValue()];
        }

        AcmeKernel::init();
        WpKernel::claimMainRequest('acme');
        WpKernel::claimShutdownGuard();
        WpRequestId::current();
        (new ReflectionProperty(WpKernel::class, 'uninstalling'))->setValue(null, ['acme_' => true]);

        foreach ($initial as $name => [$property, $default]) {
            self::assertNotSame($default, $property->getValue(), $name . ' must be set before the reset.');
        }

        WpKernel::resetAll();

        foreach ($initial as $name => [$property, $default]) {
            self::assertSame($default, $property->getValue(), $name . ' must be back to its default.');
        }

        unset($GLOBALS['__wp_test_actions']);
    }

    /**
     * Every PHP file under src/, keyed by its class name (PSR-4 Middag\WordPress\ => src/).
     *
     * @return array<string, string>
     */
    private function sourceFiles(): array
    {
        $root = \dirname(__DIR__, 2) . '/src';
        $files = [];

        $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($root, FilesystemIterator::SKIP_DOTS));

        foreach ($iterator as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $relative = substr($file->getPathname(), \strlen($root) + 1);
            $files['Middag\WordPress\\' . str_replace('/', '\\', substr($relative, 0, -4))] = $file->getPathname();
        }

        ksort($files);

        return $files;
    }
}
