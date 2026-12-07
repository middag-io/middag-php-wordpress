<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Persistence;

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Runtime\WpModelConnectionResolver;
use Middag\WordPress\Tests\Integration\Persistence\Fixture\NoteModel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * The framework's Model over `$wpdb` on a real database: the product's
 * Model slot resolves the WordPress connection adapter, whose table names
 * carry the site and product prefixes, and a model is written, read,
 * queried, updated and deleted through it.
 *
 * @internal
 */
#[CoversClass(WpModelConnectionResolver::class)]
#[CoversClass(WpdbConnectionAdapter::class)]
final class ModelOverWpdbTest extends TestCase
{
    private wpdb $wpdb;

    protected function setUp(): void
    {
        $wpdb = $GLOBALS['wpdb'];
        self::assertInstanceOf(wpdb::class, $wpdb);
        $this->wpdb = $wpdb;
        $wpdb->query("CREATE TABLE IF NOT EXISTS {$wpdb->prefix}acme_model_notes (id BIGINT(20) NOT NULL AUTO_INCREMENT PRIMARY KEY, title VARCHAR(80) NOT NULL, body TEXT NULL, `rank` INT(11) NOT NULL DEFAULT 0)");
        $wpdb->query("DELETE FROM {$wpdb->prefix}acme_model_notes");

        $connection = new WpdbConnectionAdapter($wpdb, new WpTableNames($wpdb, 'acme_model_'));
        NoteModel::setConnectionResolver(new WpModelConnectionResolver(static fn (): WpdbConnectionAdapter => $connection));
    }

    protected function tearDown(): void
    {
        NoteModel::resetSlot();
        $this->wpdb->query("DROP TABLE IF EXISTS {$this->wpdb->prefix}acme_model_notes");
    }

    #[Test]
    public function aProductModelReadsAndWritesThroughWpdb(): void
    {
        $first = NoteModel::create(['title' => "it's 100%", 'body' => '%s %1$s', 'rank' => 2]);
        NoteModel::create(['title' => 'second', 'body' => null, 'rank' => 1]);

        self::assertTrue($first->exists());
        self::assertSame(2, (int) $this->wpdb->get_var("SELECT COUNT(*) FROM {$this->wpdb->prefix}acme_model_notes"));

        $found = NoteModel::find($first->getKey());
        self::assertNotNull($found);
        self::assertSame("it's 100%", $found->title);
        self::assertSame('%s %1$s', $found->body);

        self::assertSame(['second', "it's 100%"], NoteModel::query()->orderBy('rank')->get()->map(static fn (NoteModel $note): string => (string) $note->title)->all());
        self::assertSame('second', NoteModel::where('rank', '<', 2)->first()?->title);

        $found->title = 'renamed';
        self::assertTrue($found->save());
        self::assertSame('renamed', $this->wpdb->get_var($this->wpdb->prepare("SELECT title FROM {$this->wpdb->prefix}acme_model_notes WHERE id = %d", $first->getKey())));

        self::assertTrue($found->delete());
        self::assertNull(NoteModel::find($first->getKey()));
    }
}
