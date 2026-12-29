<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// php install.php: a new site in the empty database. Out of the tests,
// because WordPress says that it is being installed for the whole process.

define('WP_INSTALLING', true);

require __DIR__ . '/load.php';

require_once ABSPATH . 'wp-admin/includes/upgrade.php';

add_filter('pre_wp_mail', '__return_true');
wp_install('Proof', 'admin', 'admin@example.org', true, '', 'password');
update_option('upload_path', getenv('CASES_UPLOADS'));
update_option('permalink_structure', '/%postname%/');
