<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Access\App\src;

use RuntimeException;
use WP_User;

/** The permissions of a person, that WordPress asks at every question, by the filter `user_has_cap`. */
final class Permissions
{
    public const array MAP = [
        'profile.read' => 'proof_profile_read',
        'contract.read' => 'proof_contract_read',
        'contract.write' => 'proof_contract_write',
        'audit.read' => 'proof_audit_read',
        'nobody.knows' => 'proof_nobody_knows',
    ];

    /**
     * @param array<string, bool> $all
     *
     * @return array<string, bool>
     */
    public static function of(array $all, mixed $asked, mixed $arguments, WP_User $person): array
    {
        $world = (new World())->read();

        if ($world['down']) {
            throw new RuntimeException('The source of the permissions does not answer.');
        }

        foreach (['profile.read', ...$world['permissions'][$person->user_login] ?? []] as $permission) {
            $all[self::MAP[$permission]] = true;
        }

        return $all;
    }
}
