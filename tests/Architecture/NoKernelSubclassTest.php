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

use PHPUnit\Framework\Attributes\CoversNothing;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use ReflectionClass;
use Symfony\Component\HttpKernel\HttpKernel;
use Symfony\Component\HttpKernel\HttpKernelInterface;

/**
 * WP-007, rule 7: every request goes through the plugin's Symfony kernel;
 * the adapter ships no kernel of its own.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoKernelSubclassTest extends TestCase
{
    #[Test]
    public function noClassExtendsOrReimplementsTheKernel(): void
    {
        self::assertFalse(class_exists('Middag\WordPress\Http\WpHttpKernel'));

        $offenders = [];
        $src = \dirname(__DIR__, 2) . '/src';

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator($src)) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            $class = 'Middag\WordPress\\' . str_replace(['/', '.php'], ['\\', ''], substr($file->getPathname(), \strlen($src) + 1));

            if (!class_exists($class) && !interface_exists($class)) {
                continue;
            }

            $reflection = new ReflectionClass($class);

            if ($reflection->isSubclassOf(HttpKernel::class) || $reflection->implementsInterface(HttpKernelInterface::class) || \in_array($reflection->getShortName(), ['HttpKernel', 'HttpKernelInterface', 'WpHttpKernel'], true)) {
                $offenders[] = $class;
            }
        }

        self::assertSame([], $offenders);
    }
}
