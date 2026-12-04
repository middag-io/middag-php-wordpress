<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Http;

/**
 * The WordPress surface a request arrived on. It decides which stored URL
 * option is the request's origin: `siteurl` for the admin, `home` for the
 * front end and the REST API.
 *
 * @api
 */
enum WpSurface: string
{
    case Admin = 'admin';

    case Front = 'front';

    case Rest = 'rest';
}
