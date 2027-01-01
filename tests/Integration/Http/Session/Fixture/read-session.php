<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

// The next request of a visitor, in a process of its own: what the session has goes out as JSON.

use Middag\Framework\Http\Session\HostSession;
use Middag\WordPress\Http\Auth\WpAuthenticator;
use Middag\WordPress\Http\Session\WpSessionStorage;
use Middag\WordPress\Runtime\WpComponentContext;
use Middag\WordPress\Tests\Integration\Http\Session\Fixture\ObjectCacheInFiles;
use Psr\Log\NullLogger;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\RequestStack;
use Symfony\Component\HttpFoundation\Session\Attribute\AttributeBag;
use Symfony\Component\HttpFoundation\Session\Flash\FlashBag;

require_once dirname(__DIR__, 5) . '/vendor/autoload.php';

[, $component, $cookies, $server] = $argv;
$_SERVER['HTTP_HOST'] = 'localhost';
$_SERVER['SERVER_NAME'] = 'localhost';
$_SERVER['REQUEST_METHOD'] = 'GET';
$_SERVER['REQUEST_URI'] = '/';

require_once rtrim((string) getenv('WORDPRESS_DIR'), '/') . '/wp-load.php';

if ($server !== '') {
    ObjectCacheInFiles::start($server);
}

$stack = new RequestStack();
$stack->push(Request::create('https://example.org/page', cookies: json_decode($cookies, true, 2, JSON_THROW_ON_ERROR)));
$session = new HostSession(
    new WpSessionStorage(new WpComponentContext($component, '1.0.0'), $stack, new WpAuthenticator(new NullLogger()), new NullLogger(), sapi: 'fpm-fcgi', headersSent: static fn (): bool => false),
    new AttributeBag(WpSessionStorage::bagKey($component, 'attributes')),
    new FlashBag(WpSessionStorage::bagKey($component, 'flashes')),
);

echo json_encode($session->all(), JSON_THROW_ON_ERROR);
