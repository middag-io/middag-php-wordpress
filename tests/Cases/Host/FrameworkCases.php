<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Host;

use Middag\Framework\Tests\Cases\CaseTestCase;
use ReflectionClass;

/** The cases of middag-io/framework, whose applications and adapters run here too. */
final class FrameworkCases
{
    public static function folder(): string
    {
        return dirname((string) (new ReflectionClass(CaseTestCase::class))->getFileName());
    }
}
