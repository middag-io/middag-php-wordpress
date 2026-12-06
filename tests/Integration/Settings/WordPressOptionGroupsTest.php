<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Settings;

use Middag\WordPress\Settings\SettingsPageRegistrar;
use PhpParser\Node;
use PhpParser\Node\Expr\Array_;
use PhpParser\Node\Expr\ArrayDimFetch;
use PhpParser\Node\Expr\Assign;
use PhpParser\Node\Expr\Variable;
use PhpParser\Node\Scalar\String_;
use PhpParser\NodeFinder;
use PhpParser\ParserFactory;
use PHPUnit\Framework\Attributes\CoversClass;
use PHPUnit\Framework\Attributes\Test;
use PHPUnit\Framework\TestCase;

/**
 * The option groups `SettingsPageRegistrar::register()` refuses cover every
 * group of the real WordPress `wp-admin/options.php`: the allowed-options
 * list it saves from, read from the installed tree.
 *
 * @internal
 */
#[CoversClass(SettingsPageRegistrar::class)]
final class WordPressOptionGroupsTest extends TestCase
{
    #[Test]
    public function everyGroupOfOptionsPhpIsRefused(): void
    {
        $file = ABSPATH . 'wp-admin/options.php';
        self::assertFileExists($file);

        $nodes = (new ParserFactory())->createForHostVersion()->parse((string) file_get_contents($file)) ?? [];
        $finder = new NodeFinder();
        $groups = [];

        foreach ($finder->find($nodes, static fn (Node $n): bool => $n instanceof Assign && $n->var instanceof Variable && $n->var->name === 'allowed_options' && $n->expr instanceof Array_) as $assign) {
            \assert($assign instanceof Assign && $assign->expr instanceof Array_);

            foreach ($assign->expr->items as $item) {
                if ($item?->key instanceof String_) {
                    $groups[] = $item->key->value;
                }
            }
        }

        foreach ($finder->find($nodes, static fn (Node $n): bool => $n instanceof ArrayDimFetch && $n->var instanceof Variable && $n->var->name === 'allowed_options' && $n->dim instanceof String_) as $fetch) {
            \assert($fetch instanceof ArrayDimFetch && $fetch->dim instanceof String_);
            $groups[] = $fetch->dim->value;
        }

        $groups = array_values(array_unique($groups));
        sort($groups);

        // The parse found the screens it is meant to find.
        foreach (['general', 'discussion', 'media', 'reading', 'writing', 'options'] as $group) {
            self::assertContains($group, $groups);
        }

        self::assertSame([], array_values(array_diff($groups, SettingsPageRegistrar::WORDPRESS_OPTION_GROUPS)), 'a group of options.php that register() does not refuse');
    }
}
