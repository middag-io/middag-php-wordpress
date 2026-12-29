<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Start;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;
use Middag\WordPress\Tests\Cases\Host\WordPressTestCase;

/** @internal */
final class StartCasesTest extends WordPressTestCase
{
    private ?StartAdapter $adapter = null;

    protected function tearDown(): void
    {
        $this->adapter?->remove();
        parent::tearDown();
    }

    protected static function set(): string
    {
        return 'start';
    }

    protected static function known(): array
    {
        return [
            'a05' => new Known(Outcome::Fails, 'Step 1 passes: the details are hidden. In step 2 nobody says the environment, and WordPress answers that it is production, by `wp_get_environment_type()`.', [2 => ['started', 'errors']]),
            'a06' => new Known(Outcome::Fails, 'For a word that it does not know, WordPress answers production, and the library cannot tell.', [1 => ['started', 'errors']]),
            'a07' => new Known(Outcome::NotHere, 'The debug mode of WordPress does not stop a plugin. Step 2 passes.', [1 => ['started', 'errors']]),
            'a10' => new Known(Outcome::Fails, 'What the plugin reads is declared with only `get` and `has`. The object behind it has `set` too, and takes a service after the start.', [2 => ['error']]),
            'a28' => new Known(Outcome::NotHere, 'Nobody runs step 2: a plugin has no setting that opens what has no mark.', notRun: [2]),
        ];
    }

    protected function adapter(array $suite, array $case, string $path): StartAdapter
    {
        return $this->adapter = new StartAdapter();
    }
}
