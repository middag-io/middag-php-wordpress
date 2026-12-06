<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Fixture\Other;

/**
 * The service behind {@see GreeterFacade}: it greets differently from the Acme one.
 *
 * @internal
 */
class Greeter
{
    public function greet(): string
    {
        return 'bonjour';
    }
}
