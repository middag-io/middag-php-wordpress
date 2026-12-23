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

use Middag\WordPress\Admin\AdminPageFallbackInterface;
use Middag\WordPress\Diagnostics\Contract\DiagnosticCheckInterface;
use Middag\WordPress\Http\Contract\RestControllerInterface;
use Middag\WordPress\Http\Contract\RouterInterface;
use Middag\WordPress\Http\Emission\SapiInterface;
use Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface;
use Middag\WordPress\Runtime\Contract\PluginUninstallInterface;
use Middag\WordPress\Security\Enum\CapabilityEnumInterface;
use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/**
 * WP-006, rule 9: no WordPress interface duplicates a framework port. The
 * interfaces under `src/` are the class D concepts the record lists, none
 * named like an interface of the framework, and the contracts that left
 * (the five-method response emitter, the jobs scheduler) do not come back.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoParallelPortTest extends TestCase
{
    /** The interfaces with no framework port (WP-006, rule 9 and its test row), and the emitter's internal seam. */
    private const array CLASS_D = [
        AdminPageFallbackInterface::class,
        DiagnosticCheckInterface::class,
        RestControllerInterface::class,
        RouterInterface::class,
        // @internal: the header side of the SAPI behind WpResponseEmitter, a test seam (WP-007, rule 11).
        SapiInterface::class,
        PersonalDataProviderInterface::class,
        CapabilityEnumInterface::class,
        // The plugin's uninstall work that needs its services (WP-011, lifecycle).
        PluginUninstallInterface::class,
    ];

    #[Test]
    public function noWordPressInterfaceDuplicatesAFrameworkPort(): void
    {
        $root = \dirname(__DIR__, 2);
        $own = $this->interfaces($root . '/src', 'Middag\WordPress\\');
        sort($own);
        $listed = self::CLASS_D;
        sort($listed);

        self::assertSame($listed, $own, 'a new interface under src/ is a framework port in disguise or a class D concept the record must list');

        $framework = array_map(
            static fn (string $name): string => substr($name, (int) strrpos($name, '\\') + 1),
            $this->interfaces($root . '/vendor/middag-io/framework/src', 'Middag\Framework\\'),
        );

        foreach ($own as $interface) {
            $short = substr($interface, (int) strrpos($interface, '\\') + 1);
            self::assertNotContains($short, $framework, $interface . ' shares its name with a framework port');
        }

        self::assertFalse(interface_exists('Middag\WordPress\Http\Contract\ResponseEmitterInterface'));
        self::assertFalse(class_exists('Middag\WordPress\Http\PhpSapiEmitter'));
        self::assertFalse(interface_exists('Middag\WordPress\Cron\Contract\JobSchedulerInterface'));
    }

    /**
     * The interfaces a source tree declares, by fully qualified name.
     *
     * @return list<string>
     */
    private function interfaces(string $directory, string $namespace): array
    {
        $found = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($directory, RecursiveDirectoryIterator::SKIP_DOTS)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $code = (string) file_get_contents($file->getPathname());

            if (preg_match('/^namespace\s+([^;]+);/m', $code, $space) !== 1 || !str_starts_with($space[1] . '\\', $namespace)) {
                continue;
            }

            if (preg_match_all('/^interface\s+(\w+)/m', $code, $names) > 0) {
                foreach ($names[1] as $name) {
                    $found[] = $space[1] . '\\' . $name;
                }
            }
        }

        return $found;
    }
}
