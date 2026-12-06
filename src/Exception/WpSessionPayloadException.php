<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Exception;

/**
 * A session record the store refuses to write: a value JSON cannot carry, or a
 * record over the size limit. The refused `save()` writes nothing.
 *
 * @api
 */
final class WpSessionPayloadException extends WordPressAdapterException
{
    /**
     * A value of the session (an object, a resource, a float that is not
     * finite) has no JSON form.
     */
    public static function notEncodable(string $reason): self
    {
        return new self(sprintf('The session holds a value JSON cannot carry (%s); store an id or a scalar and load the object.', $reason));
    }

    /**
     * The JSON record is larger than the limit of its kind of session.
     */
    public static function tooLarge(int $bytes, int $limit): self
    {
        return new self(sprintf('The session record is %d bytes, over the limit of %d; keep large data in a table of the product and a key in the session.', $bytes, $limit));
    }
}
