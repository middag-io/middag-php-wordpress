<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Bus;

use Middag\WordPress\Bus\WpFailureTable;
use Middag\WordPress\Bus\WpMessengerUninstaller;
use Middag\WordPress\Exception\WordPressConfigurationException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * WP-010, rule 17: the failure table is `<table prefix>messenger_failures`,
 * so no name the library creates, checks or drops is a WordPress table.
 *
 * @internal
 */
#[CoversClass(WpFailureTable::class)]
#[CoversClass(WpMessengerUninstaller::class)]
final class WpFailureTableTest extends TestCase
{
    /** The tables of WordPress, single site and multisite, without the site prefix. */
    private const array CORE_TABLES = [
        'posts', 'comments', 'links', 'options', 'postmeta', 'terms', 'term_taxonomy', 'term_relationships', 'termmeta', 'commentmeta',
        'users', 'usermeta', 'blogs', 'blogmeta', 'signups', 'site', 'sitemeta', 'sitecategories', 'registration_log',
        'categories', 'post2cat', 'link2cat',
    ];

    protected function tearDown(): void
    {
        unset($GLOBALS['wpdb']);
    }

    #[Test]
    public function theNameDerivesFromTheTablePrefix(): void
    {
        self::assertSame('acme_messenger_failures', WpFailureTable::forPrefix('acme_'));
        self::assertSame('acmemessenger_failures', WpFailureTable::forPrefix('acme'));
    }

    #[Test]
    public function aCoreTableNameIsRefused(): void
    {
        foreach ([...self::CORE_TABLES, 'acme_failed', 'messenger_failures_x', 'acme_messenger_failures_old'] as $table) {
            try {
                WpFailureTable::assertName($table);
                self::fail($table . ' must be refused as a failure table');
            } catch (WordPressConfigurationException $wordPressConfigurationException) {
                self::assertStringContainsString('messenger_failures', $wordPressConfigurationException->getMessage());
            }
        }

        WpFailureTable::assertName('acme_messenger_failures');
        WpFailureTable::assertName('a' . str_repeat('b', 22) . 'messenger_failures');
        $this->addToAssertionCount(2);
    }

    #[Test]
    public function aPrefixTheNameCannotCarryIsRefused(): void
    {
        foreach (['1acme_', '_acme_', 'a' . str_repeat('b', 23)] as $prefix) {
            try {
                WpFailureTable::forPrefix($prefix);
                self::fail($prefix . ' gives no valid failure table name');
            } catch (WordPressConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    #[Test]
    public function uninstallCanNeverDropACoreTable(): void
    {
        $GLOBALS['wpdb'] = new class extends wpdb {
            /** @var list<string> */
            public array $queries = [];

            public function query(mixed $query): bool
            {
                $this->queries[] = (string) $query;

                return true;
            }
        };
        $GLOBALS['__wp_test_cron'] = [];

        foreach (self::CORE_TABLES as $table) {
            try {
                WpMessengerUninstaller::uninstall('acme', $table);
                self::fail('The uninstall must refuse ' . $table);
            } catch (WordPressConfigurationException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame([], $GLOBALS['wpdb']->queries, 'no DROP reached the database');
        unset($GLOBALS['__wp_test_cron']);
    }
}
