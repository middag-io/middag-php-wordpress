<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Cache;

use Middag\Framework\Tests\Cases\Cache\App\src\Store;
use Middag\WordPress\Tests\Cases\Host\Site;
use Symfony\Component\Cache\Marshaller\DefaultMarshaller;

/**
 * What the pool of a plugin left where it keeps: in the cache server of the site,
 * or in the options table when there is none, which is what WordPress does.
 */
final class Entries
{
    public function __construct(public readonly bool $server) {}

    /** @return array<string, int> the name of each entry that has the text, and its seconds */
    public function with(string $text): array
    {
        if ($this->server) {
            return array_map(static fn (array $entry): int => $entry['seconds'], array_filter(Store::$entries, static fn (string $name): bool => str_contains($name, $text), ARRAY_FILTER_USE_KEY));
        }

        $database = Site::database();
        $rows = $database->get_results($database->prepare("SELECT SUBSTRING(option_name, 20) AS name, option_value - UNIX_TIMESTAMP() AS seconds FROM {$database->options} WHERE option_name LIKE %s", '\_transient\_timeout\_proof\_%' . $database->esc_like($text) . '%'), ARRAY_A);

        return array_map(intval(...), array_column($rows, 'seconds', 'name'));
    }

    public function lose(string $name): void
    {
        if ($this->server) {
            unset(Store::$entries[$name]);
        } else {
            delete_transient($name);
        }
    }

    public function spoil(string $name, mixed $raw): void
    {
        if ($this->server) {
            Store::$entries[$name]['value'] = serialize([$raw]);
        } else {
            set_transient($name, [base64_encode((new DefaultMarshaller())->marshall([$raw], $failed)[0])], 300);
        }
    }

    public function wait(int $seconds): void
    {
        $database = Site::database();
        $database->query("UPDATE {$database->options} SET option_value = option_value - {$seconds} WHERE option_name LIKE '\\_transient\\_timeout\\_%'");
    }
}
