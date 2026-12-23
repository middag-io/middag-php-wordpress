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
 * WP-012 rule 12: the old mail classes are gone, with no alias.
 *
 * @internal
 */
#[CoversNothing] // Runs no line of src/: it reads source, reflection or documents.
final class MailClassesGoneTest extends TestCase
{
    #[Test]
    public function theOldMailClassesDoNotExist(): void
    {
        foreach ([
            'Middag\WordPress\Mail\EmailSender',
            'Middag\WordPress\Mail\EmailTemplate',
            'Middag\WordPress\Mail\WpMailer',
            'Middag\WordPress\Support\MailSupport',
        ] as $class) {
            self::assertFalse(class_exists($class), $class);
        }

        $callers = [];
        foreach (new RecursiveIteratorIterator(new RecursiveDirectoryIterator(\dirname(__DIR__, 2) . '/src')) as $file) {
            if ($file->isFile() && str_contains((string) file_get_contents($file->getPathname()), 'wp_mail(')) {
                $callers[] = $file->getFilename();
            }
        }
        self::assertSame(['WpMailTransport.php'], $callers);
    }
}
