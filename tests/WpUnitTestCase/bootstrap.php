<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// Not under tests/: it has a link to this repository, and what reads tests/ would go round.
$vendor = dirname(__DIR__, 2) . '/.cache/wp-unit-test-case';

require $vendor . '/autoload.php';

putenv('WP_PHPUNIT__TESTS_CONFIG=' . __DIR__ . '/wp-tests-config.php');

require $vendor . '/wp-phpunit/wp-phpunit/includes/bootstrap.php';
