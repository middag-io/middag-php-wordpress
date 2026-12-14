<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Consumer\Fixture;

use Middag\Framework\Http\Attribute\Auth;
use Middag\WordPress\Privacy\Contract\PersonalDataProviderInterface;

/**
 * A privacy provider over the plugin's notes, gated on the plugin's own
 * capability.
 *
 * @internal
 */
final class NotesPrivacyProvider implements PersonalDataProviderInterface
{
    public const string KEY = 'consumer-it-notes';

    public function key(): string
    {
        return self::KEY;
    }

    public function label(): string
    {
        return 'Consumer notes';
    }

    #[Auth(capabilities: ['privacy.export'])]
    public function export(string $email, int $page): array
    {
        return ['data' => [['group_id' => 'consumer-it-notes', 'group_label' => 'Notes', 'item_id' => 'note-1', 'data' => [['name' => 'Email', 'value' => $email]]]], 'done' => true];
    }

    #[Auth(capabilities: ['privacy.export'])]
    public function erase(string $email, int $page): array
    {
        return ['items_removed' => true, 'items_retained' => false, 'messages' => [], 'done' => true];
    }
}
