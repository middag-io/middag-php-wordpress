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

use JsonException;
use Middag\Framework\Filesystem\Contract\OpenFileInterface;
use Middag\Framework\Privacy\PersonalData;
use Middag\Framework\Privacy\PlaceFailedException;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Support\UserSupport;
use WP_Error;
use WP_User_Request;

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

    /**
     * @param string $component the plugin, in the key and in the items of each place: two plugins may have a place of the same name
     */
    public function __construct(
        private PersonalData $personalData,
        private WpRequestFactory $requests,
        private string $component,
    ) {}

    /**
     * The name of each place by the key that WordPress has for it. Neither the
     * plugin nor a place may have a `:` in the name, so a key is of one place.
     *
     * @return array<string, string>
     */
    public function names(): array
    {
        $names = [];

        foreach ($this->personalData->names() as $place) {
            $names[$this->component . ':' . $place] = $place;
        }

        return $names;
    }

    /**
     * @return array{data: list<array{group_id: string, group_label: string, item_id: string, data: list<array{name: string, value: string}>}>, done: bool}|WP_Error
     */
    public function export(string $place, string $email, int $page): array|WP_Error
    {
        if (!UserSupport::currentUserCan('export_others_personal_data')) {
            return new WP_Error('forbidden', 'Sorry, you are not allowed to export this personal data.', ['status' => 403]);
        }

        $person = $this->person($email);
        $data = [];

        if ($person instanceof WP_Error) {
            return $person;
        }

        if ($person === null) {
            return ['data' => $data, 'done' => true];
        }

        $key = $this->component . ':' . $place;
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

                $data[] = ['group_id' => $key, 'group_label' => $key, 'item_id' => $key . '-' . ($index + 1), 'data' => $this->fields($item)];
            }
        } catch (JsonException) {
            return new WP_Error('personal_data_unreadable', sprintf('The personal data of "%s" has a value that cannot be written as text.', $place), ['status' => 500]);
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

        $person = $this->person($email);

        if ($person instanceof WP_Error) {
            return $person;
        }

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

        foreach ($erasure->expiring as $days => $count) {
            $messages[] = sprintf('"%s" has %d item(s) that are gone by themselves within %d day(s).', $place, $count, $days);
        }

        return ['items_removed' => $erasure->erased + $erasure->anonymized + $erasure->detached > 0, 'items_retained' => $messages !== [], 'messages' => $messages, 'done' => true];
    }

    /**
     * The account of the request: the one that WordPress wrote in it when it was
     * made, and not the one that has the e-mail now. A place that was erased
     * before may have changed the e-mail, and the person may have left it to
     * somebody else. With no request, as when other code calls the exporter, it
     * is the account that has the e-mail.
     */
    private function person(string $email): int|WP_Error|null
    {
        $current = UserSupport::idByEmail($email);
        $id = $this->requests->fromGlobals(WpSurface::Admin)->request->getInt('id');
        $request = $id > 0 ? wp_get_user_request($id) : false;

        $person = $request instanceof WP_User_Request && strcasecmp($request->email, $email) === 0 ? (int) $request->user_id : 0;

        if ($person < 1) {
            return $current;
        }

        return $current === null || $current === $person
            ? $person
            : new WP_Error('personal_data_other_account', 'The e-mail of this request is now of another account. Make a new request.', ['status' => 409]);
    }

    /**
     * WordPress drops a whole page that has a text in another encoding, and says
     * nothing, so what is not UTF-8 is replaced.
     *
     * @param array<string, mixed> $item
     *
     * @return list<array{name: string, value: string}>
     *
     * @throws JsonException for a value that has no text, such as a number that is not finite
     */
    private function fields(array $item): array
    {
        $fields = [];

        foreach ($item as $name => $value) {
            $fields[] = ['name' => mb_scrub((string) $name, 'UTF-8'), 'value' => match (true) {
                \is_string($value) => mb_scrub($value, 'UTF-8'),
                $value === null => '',
                default => json_encode($value, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE | JSON_PRESERVE_ZERO_FRACTION | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE),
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
