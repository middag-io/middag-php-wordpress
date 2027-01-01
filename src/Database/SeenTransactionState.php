<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Database;

use stdClass;
use wpdb;

/**
 * What any copy of this package may read of the transaction state on a `$wpdb`,
 * whatever its version: the four fields whose name and meaning never change.
 *
 * It only reads. The state is written by {@see WpdbConnectionAdapter} alone:
 * two plugins that do not rename the classes may load this class from one copy
 * and the adapter from another.
 *
 * @internal
 */
final readonly class SeenTransactionState
{
    /** The property of `$wpdb` that holds the state. */
    public const string PROPERTY = 'middaglib_transaction_state';

    /**
     * @param bool        $kept    whether a copy keeps a state there
     * @param null|int    $version the version of its shape, when it can be read
     * @param null|int    $depth   how many boundaries are open, or null when nobody can tell
     * @param bool        $ended   whether the server ended the transaction that is open
     * @param null|string $by      the plugin that wrote the state, when it says
     */
    private function __construct(
        public bool $kept,
        public ?int $version,
        public ?int $depth,
        public bool $ended,
        public ?string $by,
    ) {}

    public static function on(wpdb $wpdb): self
    {
        $state = $wpdb->{self::PROPERTY} ?? null;

        if ($state === null) {
            return new self(false, null, 0, false, null);
        }

        $depth = $state instanceof stdClass ? $state->depth ?? null : null;
        $ended = $state instanceof stdClass ? $state->ended ?? null : null;
        $by = $state instanceof stdClass ? $state->by ?? null : null;
        $version = $state instanceof stdClass ? $state->version ?? null : null;
        $version = \is_int($version) ? $version : null;
        $by = \is_string($by) && $by !== '' ? $by : null;

        return \is_int($depth) && $depth >= 0 && \is_bool($ended)
            ? new self(true, $version, $depth, $ended && $depth > 0, $by)
            : new self(true, $version, null, false, $by);
    }

    /**
     * Whether a boundary is open, or nobody can tell that none is.
     */
    public function mayBeOpen(): bool
    {
        return $this->depth !== 0;
    }

    /**
     * What a plugin says when the state is of a format that its copy does not
     * know.
     */
    public function anotherFormat(string $component): string
    {
        return sprintf(
            'The plugin "%s" cannot save together: %s keeps the transactions of this site in another format. Update the two plugins to their latest versions.',
            $component,
            $this->plugin(),
        );
    }

    /**
     * The other plugin, as a sentence names it.
     */
    public function plugin(): string
    {
        return $this->by === null ? 'another active plugin' : sprintf('the plugin "%s"', $this->by);
    }
}
