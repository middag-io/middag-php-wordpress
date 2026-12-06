<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Runtime\Fixture;

use Symfony\Component\DependencyInjection\Exception\ServiceNotFoundException;

/**
 * Factory of a host entry whose own dependency is missing at run time, as a
 * service locator reports it: a `ServiceNotFoundException` for another id.
 *
 * @internal
 */
final class MissingDependencyFactory
{
    public const string ABSENT = 'fixture.absent_dependency';

    public static function create(): object
    {
        throw new ServiceNotFoundException(self::ABSENT, msg: 'The dependency "' . self::ABSENT . '" of the host entry is missing.');
    }
}
