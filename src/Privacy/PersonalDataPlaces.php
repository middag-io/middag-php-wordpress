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
use Middag\Framework\Privacy\StoredMessagesPlace;
use Middag\WordPress\Http\WpRequestFactory;
use Middag\WordPress\Http\WpSurface;
use Middag\WordPress\Support\TransientSupport;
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
    /** The seconds that a page has to ask for the next one. */
    private const int STATE_LIFETIME = 3600;

    /** What the reasons of the stored messages say to who reads the answer. */
    private const array BECAUSE = [
        'only_sent' => 'the person only sent these messages, and what they carry may be about another person',
        'queued' => 'these messages will still run, and are gone after it; if one fails, ask again',
        'retrying' => 'these messages are being repeated now, and are gone when it works; if one fails, ask again',
    ];

    /** The same, for one message of the copy that the person receives. */
    private const array KEPT_BECAUSE = [
        'only_sent' => 'This message stays after a request to delete your data: you only sent it, and what it carries may be about another person.',
        'queued' => 'This message stays after a request to delete your data while it waits to run. It is gone after it. If it fails, a new request deletes it.',
        'retrying' => 'This message stays after a request to delete your data while it is being repeated. It is gone when that works. If it fails, a new request deletes it.',
    ];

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
        $state = $this->resume('export', $key, $person, $page);

        if ($state instanceof WP_Error) {
            return $state;
        }

        $before = (int) ($state['items'] ?? 0);

        try {
            $part = $this->personalData->exportPart($place, $person, $state['next'] ?? null);

            // All of them first: an item that is refused leaves no file open.
            if ($this->closeFiles($part->items)) {
                return new WP_Error('personal_data_file', sprintf('The personal data of "%s" has a file, which the export of WordPress cannot carry.', $place), ['status' => 500]);
            }

            foreach ($part->items as $index => $item) {
                $because = $place === StoredMessagesPlace::name() ? self::KEPT_BECAUSE[$item['kept_after_erasure'] ?? ''] ?? null : null;
                $item = $because === null ? $item : $item + ['kept_because' => $because];
                $data[] = ['group_id' => $key, 'group_label' => $key, 'item_id' => $key . '-' . ($before + $index + 1), 'data' => $this->fields($item)];
            }
        } catch (JsonException) {
            return new WP_Error('personal_data_unreadable', sprintf('The personal data of "%s" has a value that cannot be written as text.', $place), ['status' => 500]);
        } catch (PlaceFailedException) {
            return new WP_Error('personal_data_failed', sprintf('The personal data of "%s" could not be exported. The log of the plugin has the failure.', $place), ['status' => 500]);
        }

        if ($part->next !== null) {
            $this->goOn('export', $key, $person, $page, ['next' => $part->next, 'items' => $before + \count($data)]);
        }

        return ['data' => $data, 'done' => $part->next === null];
    }

    /**
     * @return array{items_removed: bool, items_retained: bool, messages: list<string>, done: bool}|WP_Error
     */
    public function erase(string $place, string $email, int $page): array|WP_Error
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

        $key = $this->component . ':' . $place;
        $state = $this->resume('erase', $key, $person, $page);

        if ($state instanceof WP_Error) {
            return $state;
        }

        try {
            $part = $this->personalData->erasePart($place, $person, $state['next'] ?? null);
        } catch (PlaceFailedException) {
            return new WP_Error('personal_data_failed', sprintf('The personal data of "%s" could not be erased. The log of the plugin has the failure. Ask again to complete it.', $place), ['status' => 500]);
        }

        $erasure = $part->erasure;
        $kept = $this->add($state['kept'] ?? [], $erasure->kept);
        $expiring = $this->add($state['expiring'] ?? [], $erasure->expiring);
        $removed = $erasure->erased + $erasure->anonymized + $erasure->detached > 0;

        // WordPress adds up the answers, and shows every message: they are said once, at the end.
        if ($part->next !== null) {
            $this->goOn('erase', $key, $person, $page, ['next' => $part->next, 'kept' => $kept, 'expiring' => $expiring]);

            return ['items_removed' => $removed, 'items_retained' => $kept !== [] || $expiring !== [], 'messages' => [], 'done' => false];
        }

        $messages = [];

        foreach ($kept as $reason => $count) {
            $messages[] = sprintf('"%s" kept %d item(s): %s.', $place, $count, ($place === StoredMessagesPlace::name() ? self::BECAUSE[$reason] ?? null : null) ?? $reason);
        }

        foreach ($expiring as $days => $count) {
            $messages[] = sprintf('"%s" has %d item(s) that are gone by themselves within %d day(s).', $place, $count, $days);
        }

        return ['items_removed' => $removed, 'items_retained' => $messages !== [], 'messages' => $messages, 'done' => true];
    }

    /**
     * What the page before left for this one: nothing for the first page. Without
     * it the place is not read from the start, which would repeat items, and the
     * request stops, so it is never taken as complete.
     *
     * @return array{next?: string, items?: int, kept?: array<string, int>, expiring?: array<int, int>}|WP_Error
     */
    private function resume(string $operation, string $key, int $person, int $page): array|WP_Error
    {
        if ($page <= 1) {
            return [];
        }

        $state = TransientSupport::get($this->stateName($operation, $key, $person, $page));

        return \is_array($state) && \is_string($state['next'] ?? null)
            ? $state
            : new WP_Error('personal_data_restart', sprintf('Where the page before stopped in "%s" is not known any more. Ask again from the start.', $key), ['status' => 409]);
    }

    /**
     * @param array<string, mixed> $state
     */
    private function goOn(string $operation, string $key, int $person, int $page, array $state): void
    {
        TransientSupport::set($this->stateName($operation, $key, $person, max(1, $page) + 1), $state, self::STATE_LIFETIME);
    }

    /**
     * Of one page of one request by one administrator, so two that run together
     * never take the place of each other.
     */
    private function stateName(string $operation, string $key, int $person, int $page): string
    {
        $request = $this->requests->fromGlobals(WpSurface::Admin)->request->getInt('id');

        return 'middaglib_privacy_' . hash('xxh128', implode('|', [$operation, $key, $person, $page, $request, get_current_user_id()]));
    }

    /**
     * @template TKey of array-key
     *
     * @param array<TKey, int> $totals
     * @param array<TKey, int> $more
     *
     * @return array<TKey, int>
     */
    private function add(array $totals, array $more): array
    {
        foreach ($more as $reason => $count) {
            $totals[$reason] = ($totals[$reason] ?? 0) + $count;
        }

        return $totals;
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
