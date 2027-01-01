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

use Middag\WordPress\Runtime\WpTransactionFormatNotice;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;
use stdClass;
use wpdb;

/**
 * @internal
 */
final class WpTransactionFormatNoticeTest extends TestCase
{
    protected function setUp(): void
    {
        $GLOBALS['wpdb'] = new wpdb();
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => true];
    }

    protected function tearDown(): void
    {
        unset($GLOBALS['__wp_test_caps'], $GLOBALS['wpdb']);
    }

    #[Test]
    #[DataProvider('states')]
    public function itShowsBesideAStateOfAnotherFormatOnly(mixed $state, ?string $shown): void
    {
        $GLOBALS['wpdb']->middaglib_transaction_state = $state;
        ob_start();
        (new WpTransactionFormatNotice('acme', 'acme_'))->render();
        $html = (string) ob_get_clean();

        $shown === null ? self::assertSame('', $html) : self::assertStringContainsString($shown, $html);
    }

    /** @return iterable<string, array{mixed, null|string}> */
    public static function states(): iterable
    {
        $state = static fn (array $fields): stdClass => (object) $fields;

        yield 'none' => [null, null];

        yield 'the same' => [$state(['version' => 2, 'depth' => 0, 'ended' => false]), null];

        yield 'a newer one' => [$state(['version' => 3, 'depth' => 0, 'ended' => false, 'by' => '<b>orders']), 'the plugin &quot;&lt;b&gt;orders&quot; keeps the transactions of this site in another format'];

        yield 'an older one' => [$state(['version' => 1, 'depth' => 0, 'ended' => false]), 'another active plugin keeps the transactions'];

        yield 'one that cannot be read' => ['x', 'another active plugin keeps the transactions'];
    }

    #[Test]
    public function whoCannotManagePluginsSeesNothing(): void
    {
        $GLOBALS['wpdb']->middaglib_transaction_state = 'x';
        $GLOBALS['__wp_test_caps'] = ['activate_plugins' => false];
        $this->expectOutputString('');

        (new WpTransactionFormatNotice('acme', 'acme_'))->render();

        // And it costs them nothing.
        unset($GLOBALS['wpdb']->middaglib_transaction_state);
        (new WpTransactionFormatNotice('acme', 'acme_'))->render();
        self::assertFalse(isset($GLOBALS['wpdb']->middaglib_transaction_state));
    }

    /** Nobody used the database yet: the notice leaves the state for the next plugin to find, and sends nothing. */
    #[Test]
    public function itLeavesTheFormatOfThisPluginForTheNextOne(): void
    {
        $this->expectOutputString('');
        (new WpTransactionFormatNotice('acme', 'acme_'))->render();

        self::assertSame([2, 'acme'], [$GLOBALS['wpdb']->middaglib_transaction_state->version, $GLOBALS['wpdb']->middaglib_transaction_state->by]);
        self::assertSame([], $GLOBALS['wpdb']->calls);
    }
}
