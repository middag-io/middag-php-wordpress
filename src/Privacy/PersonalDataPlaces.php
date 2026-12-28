<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Privacy;

use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\PlaceFailedException;
use Middag\WordPress\Support\UserSupport;
use WP_Error;

/**
 * The places of personal data that the modules declare, in the form that the
 * privacy tool of WordPress asks for: one exporter and one eraser for each.
 *
 * WordPress works by e-mail and a place by the id of the account, so the account
 * is found here. A place that fails gives a `WP_Error`, and WordPress stops the
 * request there: it is never taken as complete.
 *
 * @internal
 */
final readonly class PersonalDataPlaces
{
    /** The items of one page: WordPress asks again until a page says it is the last. */
    public const int PAGE = 100;

    public function __construct(private PersonalData $personalData) {}

    /**
     * @return list<string>
     */
    public function names(): array
    {
        return $this->personalData->names();
    }

    /**
     * @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}|WP_Error
     */
    public function export(string $place, string $email, int $page): array|WP_Error
    {
        if (!UserSupport::currentUserCan('export_others_personal_data')) {
            return new WP_Error('forbidden', 'Sorry, you are not allowed to export this personal data.', ['status' => 403]);
        }

        $person = UserSupport::idByEmail($email);
        $data = [];

        if ($person === null) {
            return ['data' => $data, 'done' => true];
        }

        $first = (max(1, $page) - 1) * self::PAGE;
        $done = true;

        try {
            foreach ($this->personalData->exportFrom($place, $person) as $index => $item) {
                if ($this->closeFiles($item)) {
                    return new WP_Error('personal_data_file', sprintf('The personal data of "%s" has a file, which the export of WordPress cannot carry.', $place), ['status' => 500]);
                }

                if ($index < $first) {
                    continue;
                }

                if (\count($data) === self::PAGE) {
                    $done = false;

                    break;
                }

                $data[] = ['group_id' => $place, 'group_label' => $place, 'item_id' => $place . '-' . ($index + 1), 'data' => $this->fields($item)];
            }
        } catch (PlaceFailedException) {
            return new WP_Error('personal_data_failed', sprintf('The personal data of "%s" could not be exported. The log of the plugin has the failure.', $place), ['status' => 500]);
        }

        return ['data' => $data, 'done' => $done];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: true}|WP_Error
     */
    public function erase(string $place, string $email): array|WP_Error
    {
        if (!UserSupport::currentUserCan('erase_others_personal_data')) {
            return new WP_Error('forbidden', 'Sorry, you are not allowed to erase this personal data.', ['status' => 403]);
        }

        $person = UserSupport::idByEmail($email);

        if ($person === null) {
            return ['items_removed' => false, 'items_retained' => false, 'messages' => [sprintf('No account has this e-mail, so "%s" was not searched.', $place)], 'done' => true];
        }

        try {
            $erasure = $this->personalData->eraseFrom($place, $person);
        } catch (PlaceFailedException) {
            return new WP_Error('personal_data_failed', sprintf('The personal data of "%s" could not be erased. The log of the plugin has the failure. Ask again to complete it.', $place), ['status' => 500]);
        }

        $messages = [];

        foreach ($erasure->kept as $reason => $count) {
            $messages[] = sprintf('"%s" kept %d item(s): %s.', $place, $count, $reason);
        }

        return ['items_removed' => $erasure->erased + $erasure->anonymized > 0, 'items_retained' => $messages !== [], 'messages' => $messages, 'done' => true];
    }

    /**
     * @param array<string, mixed> $item
     *
     * @return list<array{name: string, value: string}>
     */
    private function fields(array $item): array
    {
        $fields = [];

        foreach ($item as $name => $value) {
            $fields[] = ['name' => (string) $name, 'value' => match (true) {
                \is_string($value) => $value,
                $value === null => '',
                default => (string) json_encode($value, JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
            }];
        }

        return $fields;
    }

    /**
     * Whether the item has the content of a file, which is closed.
     *
     * @param array<array-key, mixed> $item
     */
    private function closeFiles(array $item): bool
    {
        $found = false;

        array_walk_recursive($item, static function (mixed $value) use (&$found): void {
            if ($value instanceof OpenFileInterface) {
                $value->close();
                $found = true;
            }
        });

        return $found;
    }
}
