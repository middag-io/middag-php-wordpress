<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http\Session;

use DateTimeImmutable;
use Generator;
use Middag\Framework\Kernel\Contract\HostComponentContextInterface;
use Middag\Framework\Privacy\Contract\PersonalDataPlaceInterface;
use Middag\Framework\Privacy\PlaceErasure;
use Middag\WordPress\Database\WpDatabaseError;
use Middag\WordPress\Exception\WpTransportException;
use Middag\WordPress\Runtime\WpGlobals;

/**
 * The place of personal data of the plugin's own sessions of a logged-in person
 * (WP-013, FW-027), in the whole network.
 *
 * The copy says that there is a session and until when it is valid, and nothing of
 * what is in it. An erasure removes all of them. The login of WordPress goes on:
 * it is not of the plugin. The session of a visitor has no account, and ends by
 * itself.
 *
 * @internal
 */
final readonly class WpSessionsPlace implements PersonalDataPlaceInterface
{
    private const int PAGE = 100;

    public function __construct(private HostComponentContextInterface $component) {}

    public static function name(): string
    {
        return 'middag.sessions';
    }

    public function export(int|string $person): iterable
    {
        foreach ($this->rows($person) as $row) {
            $record = json_decode((string) $row['meta_value'], true);
            $until = \is_array($record) && \is_int($record['exp'] ?? null) ? (new DateTimeImmutable('@' . $record['exp']))->format(DATE_ATOM) : null;

            yield ['session' => (int) $row['umeta_id'], 'valid_until' => $until];
        }
    }

    public function erase(int|string $person): PlaceErasure
    {
        $erased = 0;

        foreach ($this->rows($person) as $row) {
            $erased += delete_metadata_by_mid('user', (int) $row['umeta_id']) ? 1 : 0;
        }

        return PlaceErasure::of(erased: $erased);
    }

    /**
     * @return Generator<int, array<string, mixed>>
     */
    private function rows(int|string $person): Generator
    {
        $wpdb = WpGlobals::wpdb();
        $like = $wpdb->esc_like(WpSessionStorage::META_PREFIX . WpSessionStorage::componentHash($this->component->componentName()) . '_') . '%';
        $after = 0;

        do {
            $rows = $wpdb->get_results($wpdb->prepare("SELECT umeta_id, meta_value FROM {$wpdb->usermeta} WHERE user_id = %d AND meta_key LIKE %s AND umeta_id > %d ORDER BY umeta_id ASC LIMIT %d", (int) $person, $like, $after, self::PAGE), ARRAY_A);

            if (!\is_array($rows) || $wpdb->last_error !== '') {
                throw new WpTransportException('The sessions of the plugin could not be read.', 0, WpDatabaseError::cause($wpdb));
            }

            foreach ($rows as $row) {
                $after = (int) $row['umeta_id'];

                yield $row;
            }
        } while (\count($rows) === self::PAGE);
    }
}
