<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Http\Routing;

use Middag\WordPress\Http\Routing\PublicRouteRegistrar;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Runtime\Fixture\Front\OrdersController;
use Middag\WordPress\Tests\Runtime\Fixture\FrontKernel;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;

/**
 * WP-008 rule 21, "Flush": `register()` keeps a fingerprint of the
 * product's rules in `<component>_rewrite_fingerprint` and flushes the rules
 * once, soft, when it changed or a rule of the product is missing from the
 * stored `rewrite_rules`; activation deletes the fingerprint and
 * deactivation deletes it with the rules.
 *
 * @internal
 */
#[CoversClass(PublicRouteRegistrar::class)]
#[CoversClass(WpKernel::class)]
final class PublicRouteRewriteTest extends FrontEntryTestCase
{
    private const string FINGERPRINT = FrontKernel::COMPONENT . '_rewrite_fingerprint';

    #[Test]
    public function aChangedFingerprintFlushesOnce(): void
    {
        $this->boot();
        self::assertSame([false], $GLOBALS['__wp_test_flush_rewrite'], 'The first init flushes once, soft.');
        self::assertIsString($GLOBALS['__wp_test_options'][self::FINGERPRINT] ?? null);
        self::assertTrue($GLOBALS['__wp_test_option_autoload'][self::FINGERPRINT]);
        $stored = $GLOBALS['__wp_test_options'][self::FINGERPRINT];

        $this->storeTheProductRules();
        $this->resetProduct();
        $this->boot();
        self::assertSame([false], $GLOBALS['__wp_test_flush_rewrite'], 'The same rules flush nothing.');

        // An update that changes a route: one flush, and the new fingerprint.
        FrontKernel::$routes = static function (PublicRouteRegistrar $public): void {
            FrontKernel::addRoutes($public);
            $public->addRoute('greeting', '/greeting', OrdersController::class, 'hello', [], ['GET']);
        };
        $this->resetProduct();
        $this->boot();
        self::assertSame([false, false], $GLOBALS['__wp_test_flush_rewrite']);
        self::assertNotSame($stored, $GLOBALS['__wp_test_options'][self::FINGERPRINT]);
    }

    #[Test]
    public function theFirstInitAfterActivationFlushes(): void
    {
        $this->boot();
        $this->storeTheProductRules();
        $GLOBALS['__wp_test_flush_rewrite'] = [];

        FrontKernel::activate();
        self::assertArrayNotHasKey(self::FINGERPRINT, $GLOBALS['__wp_test_options']);

        $this->resetProduct();
        $this->boot();
        self::assertSame([false], $GLOBALS['__wp_test_flush_rewrite']);
    }

    #[Test]
    public function aFlushWithoutTheProductIsRepairedOnTheNextInit(): void
    {
        $this->boot();
        $GLOBALS['__wp_test_flush_rewrite'] = [];

        // Another flush ran without the product's rules (a failed boot,
        // WP-CLI with --skip-plugins): the fingerprint is unchanged.
        $GLOBALS['__wp_test_options']['rewrite_rules'] = ['^sample-page/?$' => 'index.php?pagename=sample-page'];

        $this->resetProduct();
        $this->boot();
        self::assertSame([false], $GLOBALS['__wp_test_flush_rewrite']);
    }

    #[Test]
    public function aRuleAFilterKeepsOutFlushesOncePerStoredRules(): void
    {
        $this->boot();
        $GLOBALS['__wp_test_flush_rewrite'] = [];

        // A `rewrite_rules_array` filter of another plugin strips the rule:
        // the flush stores the rules without it again.
        $GLOBALS['__wp_test_options']['rewrite_rules'] = ['^sample-page/?$' => 'index.php?pagename=sample-page'];

        for ($request = 0; $request < 3; ++$request) {
            $this->resetProduct();
            $this->boot();
        }

        self::assertSame([false], $GLOBALS['__wp_test_flush_rewrite'], 'A repair that changed nothing is not repeated on every request.');

        // Other stored rules, still without the product's: one more repair.
        $GLOBALS['__wp_test_options']['rewrite_rules'] = ['^about/?$' => 'index.php?pagename=about'];
        $this->resetProduct();
        $this->boot();
        self::assertSame([false, false], $GLOBALS['__wp_test_flush_rewrite']);

        // The rules are back: the plain fingerprint again, and no flush.
        $this->storeTheProductRules();
        $this->resetProduct();
        $this->boot();
        $this->resetProduct();
        $this->boot();
        self::assertSame([false, false], $GLOBALS['__wp_test_flush_rewrite']);
    }

    #[Test]
    public function deactivationRemovesTheRules(): void
    {
        $this->boot();
        $this->storeTheProductRules();

        FrontKernel::deactivate();

        self::assertArrayNotHasKey(self::FINGERPRINT, $GLOBALS['__wp_test_options']);
        self::assertArrayNotHasKey('rewrite_rules', $GLOBALS['__wp_test_options']);
    }

    /**
     * What WordPress stores after the flush: every recorded rule.
     */
    private function storeTheProductRules(): void
    {
        $rules = ['^sample-page/?$' => 'index.php?pagename=sample-page'];

        foreach ($GLOBALS['__wp_test_rewrite_rules'] as $rule) {
            $rules[$rule['regex']] = $rule['query'];
        }

        $GLOBALS['__wp_test_options']['rewrite_rules'] = $rules;
    }
}
