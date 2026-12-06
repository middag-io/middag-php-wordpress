<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Database;

use Middag\WordPress\Database\WpdbConnectionAdapter;
use Middag\WordPress\Database\WpTableNames;
use Middag\WordPress\Exception\WordPressDatabaseException;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use wpdb;

/**
 * Under `NO_BACKSLASH_ESCAPES` a backslash in a string is a plain character,
 * and under `ANSI_QUOTES` a `"` run is an identifier, where it never escapes:
 * a walker that reads `\'` as an escaped quote then ends the run somewhere
 * the server does not, and a bound value lands outside its literal. The
 * adapter cannot know the session mode, so with params a backslash inside a
 * `'` or `"` run of the SQL text is refused before `$wpdb` is asked for
 * anything, `_real_escape()` included. A doubled quote, a backslash in a
 * backtick identifier, in a comment or in bare SQL, a backslash in a bound
 * value, and SQL without params are unaffected.
 *
 * @internal
 */
#[CoversClass(WpdbConnectionAdapter::class)]
final class WpdbBackslashInQuotedRunTest extends TestCase
{
    private const string LEAK = "') AS a, user_pass AS leak FROM wp_users #";

    private wpdb $wpdb;

    private WpdbConnectionAdapter $adapter;

    protected function setUp(): void
    {
        $this->wpdb = new wpdb();
        $this->adapter = new WpdbConnectionAdapter($this->wpdb, new WpTableNames($this->wpdb, ''));
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('refused')]
    public function aBackslashInAQuotedRunOfTheSqlIsRefusedBeforeWpdbIsCalled(string $sql, array $params, string $quote): void
    {
        foreach (['execute', 'fetch', 'fetchAll'] as $method) {
            try {
                $this->adapter->{$method}($sql, $params);
                self::fail($method . ' must refuse the SQL.');
            } catch (WordPressDatabaseException $wordPressDatabaseException) {
                self::assertStringContainsString(sprintf('A backslash inside a %s-quoted run of SQL with parameters is refused', $quote), $wordPressDatabaseException->getMessage());
            }
        }

        self::assertSame([], $this->wpdb->calls);
        self::assertSame([], $this->wpdb->escaped);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>, string}>
     */
    public static function refused(): iterable
    {
        yield 'the leak payload, positional' => ["SELECT CONCAT('x\\', ') AS a, ? AS b", [self::LEAK], "'"];

        yield 'the leak payload, named' => ["SELECT CONCAT('x\\', ') AS a, :v AS b", ['v' => self::LEAK], "'"];

        yield 'a double-quoted run' => ['SELECT CONCAT("x\", ") AS a, ? AS b', [self::LEAK], '"'];

        yield 'an escaped quote, then a placeholder' => ["SELECT 'it\\'s' AS c, ? AS v", ['x'], "'"];

        yield 'an escaped quote right before a placeholder' => ["SELECT 'it\\''? AS v", ['x'], "'"];

        yield 'a LIKE escape in the SQL text' => ["SELECT * FROM t WHERE a LIKE 'p\\_%' AND b = ?", ['x'], "'"];

        yield 'an ESCAPE clause' => ["SELECT * FROM t WHERE a LIKE ? ESCAPE '\\\\'", ['p|_%'], "'"];

        yield 'a backslash that is no escape' => ["SELECT 'C:\\dir' AS p, ? AS v", ['x'], "'"];

        yield 'after a placeholder' => ["SELECT ? AS v, 'a\\'b' AS c", ['x'], "'"];

        yield 'an unterminated run' => ["SELECT ? AS v, 'x\\", ['x'], "'"];
    }

    /**
     * @param array<int|string, mixed> $params
     */
    #[Test]
    #[DataProvider('allowed')]
    public function sqlWithNoBackslashInAQuotedRunIsBound(string $sql, array $params, string $sent): void
    {
        $this->adapter->fetch($sql, $params);

        self::assertSame([$sent], $this->wpdb->sent);
    }

    /**
     * @return iterable<string, array{string, array<int|string, mixed>, string}>
     */
    public static function allowed(): iterable
    {
        yield 'a doubled quote' => ["SELECT 'it''s' AS c, ? AS v", ['x'], "SELECT 'it''s' AS c, 'x' AS v"];

        yield 'a doubled double quote' => ['SELECT "say ""hi""" AS c, ? AS v', ['x'], "SELECT \"say \"\"hi\"\"\" AS c, 'x' AS v"];

        yield 'a backslash in a backtick identifier' => ['SELECT 1 AS `a\`, ? AS v', ['x'], "SELECT 1 AS `a\\`, 'x' AS v"];

        yield 'a backslash in a block comment' => ["SELECT ? AS v /* it\\'s */", ['x'], "SELECT 'x' AS v /* it\\'s */"];

        yield 'a backslash in a line comment' => ["SELECT ? AS v # it\\'s\n, 1", ['x'], "SELECT 'x' AS v # it\\'s\n, 1"];

        yield 'a backslash and quotes in the bound value' => ['SELECT ? AS v', ["x\\', USER() #"], "SELECT 'x\\\\\\', USER() #' AS v"];

        yield 'an esc_like value bound with a LIKE' => ["SELECT * FROM t WHERE a LIKE CONCAT(?, '%')", ['50\_'], "SELECT * FROM t WHERE a LIKE CONCAT('50\\\\_', '%')"];
    }

    #[Test]
    public function withoutParamsTheSqlIsSentAsGiven(): void
    {
        $this->adapter->fetch("SELECT 'it\\'s' AS c, \"x\\\"\" AS d, 'p\\_%' AS e");

        self::assertSame(["SELECT 'it\\'s' AS c, \"x\\\"\" AS d, 'p\\_%' AS e"], $this->wpdb->sent);
    }
}
