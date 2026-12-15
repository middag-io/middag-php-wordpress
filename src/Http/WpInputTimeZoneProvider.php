<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

use DateTimeZone;
use Middag\Framework\Shared\Contract\InputTimeZoneProviderInterface;

/**
 * The input time zone of the framework's date rule on WordPress: the site time
 * zone, `wp_timezone()` (WP-006, row 48).
 *
 * WordPress has one time zone per site and none per user: the `timezone_string`
 * option (Settings > General), or a fixed UTC offset from `gmt_offset` when the
 * site picked an offset instead of a city. It is asked on every read, so a
 * change of the setting, or `switch_to_blog()` on a network, takes effect on
 * the next read.
 *
 * A date-time a person typed without an offset (`2026-12-11T10:00`) is then
 * read in that zone, and a calendar date becomes 00:00 there. The request
 * never chooses the zone.
 *
 * The adapter does not bind it: `WpBootstrap::configure()` leaves the
 * framework default (UTC) in place, and the plugin's composition root binds
 * this class to `InputTimeZoneProviderInterface` when it wants the site time
 * zone.
 *
 * @api
 */
final readonly class WpInputTimeZoneProvider implements InputTimeZoneProviderInterface
{
    public function inputTimeZone(): DateTimeZone
    {
        return wp_timezone();
    }
}
