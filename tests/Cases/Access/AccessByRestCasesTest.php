<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Access;

use Middag\Framework\Tests\Cases\Known;
use Middag\Framework\Tests\Cases\Outcome;

/**
 * The same cases with the routes of the REST API, where WordPress knows a person only with a number of the page.
 *
 * @internal
 */
final class AccessByRestCasesTest extends AccessCasesTest
{
    protected static function paths(): array
    {
        return ['REST', 'REST ' . AccessAdapter::OLD_BROWSER];
    }

    protected static function known(): array
    {
        $anonymous = 'It is refused, with 401 and not 403: in the REST API, WordPress takes a session with no number of the page as nobody, before the library.';

        $ended = 'By a page it is 401. In the REST API it is refused with 403, and nothing runs: the number of the page is of the session that ended, and WordPress answers `rest_cookie_invalid_nonce` before the library.';

        return [
            's04' => new Known(Outcome::NotHere, $ended, [3 => ['status']]),
            's05' => new Known(Outcome::NotHere, $ended, [5 => ['status'], 6 => ['status']]),
            's06' => new Known(Outcome::NotHere, $anonymous, [2 => ['status'], 3 => ['status'], 4 => ['status'], 5 => ['status']]),
            's07' => new Known(Outcome::NotHere, $anonymous, [2 => ['status']]),
            's10' => new Known(Outcome::NotHere, 'A link opens a page, and not an address of the REST API. By a page it works.', [2 => ['status', 'ran']]),
        ] + parent::known();
    }
}
