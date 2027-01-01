<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Integration\Conformance;

use LogicException;
use Middag\WordPress\Runtime\WpKernel;
use Middag\WordPress\Tests\Conformance\WpAccessKit;
use Middag\WordPress\Tests\Runtime\Fixture\AccessKitKernel;
use WP_Session_Tokens;
use WP_User;

/**
 * The access kit's WordPress ports on a real WordPress: a caller is a real
 * user set with `wp_set_current_user()`, a granted key is the mapped
 * capability added to that user, and the nonces are WordPress's own. Kit id
 * 1 is the site's administrator, so a role that holds every core
 * capability still holds none of the plugin's; any other id is a
 * subscriber created with that id.
 *
 * @internal
 */
trait RealWordPressAccessKit
{
    use WpAccessKit;

    /** @var list<int> */
    private static array $created = [];

    public static function tearDownAfterClass(): void
    {
        require_once ABSPATH . 'wp-admin/includes/user.php';

        foreach (self::$created as $id) {
            wp_delete_user($id);
        }

        self::$created = [];
        $admin = get_userdata(1);

        if ($admin instanceof WP_User) {
            foreach (AccessKitKernel::CAPABILITIES as $capability) {
                $admin->remove_cap($capability);
            }
        }

        parent::tearDownAfterClass();
    }

    protected function tearDown(): void
    {
        WpKernel::resetAll();
        wp_set_current_user(0);
        $_SERVER['REQUEST_METHOD'] = 'GET';
        $_SERVER['REQUEST_URI'] = '/';
        unset($_SERVER['HTTP_X_WP_NONCE'], $_SERVER['HTTP_ORIGIN'], $_COOKIE[LOGGED_IN_COOKIE]);
        $_GET = [];
        $_POST = [];
    }

    protected function actAsAnonymous(): void
    {
        wp_set_current_user(0);
    }

    /**
     * A WordPress user id is an integer (WP-008, rule 7): the kit proves the
     * integer path with a large id instead of a string one.
     */
    protected function supportsStringIds(): bool
    {
        return false;
    }

    /**
     * @param list<string> $grantedKeys
     */
    protected function actAsUser(int|string $id, array $grantedKeys = []): void
    {
        if (!\is_int($id)) {
            // supportsStringIds() is false, so the kit never asks for one.
            throw new LogicException('A WordPress user id is an integer; WpAuthenticator::id() is ?int (WP-008, rule 7).');
        }

        $user = $this->user($id);

        foreach (AccessKitKernel::CAPABILITIES as $key => $capability) {
            \in_array($key, $grantedKeys, true) ? $user->add_cap($capability) : $user->remove_cap($capability);
        }

        // wp_set_current_user() keeps the current object for the same id.
        wp_set_current_user(0);
        wp_set_current_user($id);
    }

    protected function openSession(int|string $id): string
    {
        $user = $this->user((int) $id);
        $expiration = time() + HOUR_IN_SECONDS;
        $token = WP_Session_Tokens::get_instance($user->ID)->create($expiration);

        return wp_generate_auth_cookie($user->ID, $expiration, 'logged_in', $token);
    }

    protected function actWithSession(string $session): void
    {
        $_COOKIE[LOGGED_IN_COOKIE] = $session;
        // As at the start of a request: WordPress asks the cookie who it is.
        $GLOBALS['current_user'] = null;
        wp_get_current_user();
    }

    /**
     * The origin of the site, the one a same-site request carries.
     */
    protected function origin(): string
    {
        return (string) preg_replace('#^(https?://[^/]+).*$#', '$1', home_url('/'));
    }

    private function user(int $id): WP_User
    {
        if (!get_userdata($id) instanceof WP_User) {
            global $wpdb;

            $wpdb->insert($wpdb->users, [
                'ID' => $id,
                'user_login' => 'access_kit_' . $id,
                'user_nicename' => 'access_kit_' . $id,
                'user_pass' => wp_hash_password(wp_generate_password()),
                'user_email' => 'kit' . $id . '@access-kit.example.org',
                'user_registered' => gmdate('Y-m-d H:i:s'),
                'display_name' => 'access_kit_' . $id,
            ]);
            wp_cache_delete($id, 'users');
            self::$created[] = $id;
            (new WP_User($id))->set_role('subscriber');
        }

        $user = get_userdata($id);
        self::assertInstanceOf(WP_User::class, $user);

        return $user;
    }
}
