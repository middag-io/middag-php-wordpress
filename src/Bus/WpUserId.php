<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Bus;

use Middag\Framework\Bus\Context\UserContextStamp;
use Middag\WordPress\Exception\WpTransportException;
use Symfony\Component\Messenger\Envelope;

/**
 * The two rules for the user of a message (WP-010, rule 11).
 *
 * A transport carries the id of the `UserContextStamp` with its type: an
 * integer above zero, or a string of at most 191 characters, letters, digits
 * and `._:@-`, starting with a letter or a digit (a UUID passes). Anything
 * else is refused before a schedule. The receiving side sets a WordPress user
 * only from an integer above zero: a string id is never a WordPress user.
 *
 * @internal
 */
final class WpUserId
{
    private const string STRING_ID = '/^[A-Za-z0-9][A-Za-z0-9._:@-]{0,190}$/D';

    /**
     * @throws WpTransportException when the stamp holds an id no transport carries
     */
    public static function assertTransportable(Envelope $envelope): void
    {
        foreach ($envelope->all(UserContextStamp::class) as $stamp) {
            if (!$stamp instanceof UserContextStamp) {
                continue;
            }

            $id = $stamp->getUserId();

            if ($id === null || (\is_int($id) && $id > 0) || (\is_string($id) && preg_match(self::STRING_ID, $id) === 1)) {
                continue;
            }

            throw new WpTransportException(sprintf(
                'The user context of %s is not a valid user id (%s): an integer above zero or a string of letters, digits and "._:@-" is required.',
                $envelope->getMessage()::class,
                get_debug_type($id),
            ));
        }
    }

    /**
     * The WordPress user id of a stamp id: an integer above zero, or null
     * when the id cannot name a WordPress user.
     */
    public static function wordPressUser(int|string $id): ?int
    {
        return \is_int($id) && $id > 0 ? $id : null;
    }
}
