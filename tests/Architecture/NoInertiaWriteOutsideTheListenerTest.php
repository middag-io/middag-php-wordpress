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

/**
 * WP-011, "Inertia has one writer": no code of the library writes the
 * process-wide Inertia state; the framework's InertiaRequestListener does, on
 * the main request.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class NoInertiaWriteOutsideTheListenerTest extends TestCase
{
    private const string WRITE = '/\b(InertiaFactory::(set\w+|bindRequestStack|reset)|InertiaVersionManager::(set\w+|reset)|InertiaManager::(share|flush)|FrameworkInertia\w*::(set\w+|reset))\s*\(/';

    #[Test]
    public function noOtherCallerWritesInertiaState(): void
    {
        $offenders = [];

        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src')) as $file) {
            if (!$file->isFile() || $file->getExtension() !== 'php') {
                continue;
            }

            foreach (file($file->getPathname()) ?: [] as $number => $line) {
                if (preg_match(self::WRITE, $line) === 1) {
                    $offenders[] = $file->getFilename() . ':' . ($number + 1) . ': ' . trim($line);
                }
            }
        }

        self::assertSame([], $offenders);
        self::assertMatchesRegularExpression(self::WRITE, 'InertiaVersionManager::setVersion($v);', 'the pattern catches a write');
    }
}
