<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2027 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Logging;

use Middag\Framework\Logging\ErrorLogFallbackLogger;
use Middag\Framework\Logging\FailSafeLogger;
use Middag\Framework\Logging\RedactingLogger;
use Middag\Framework\Logging\Redactor\DefaultSecretRedactor;
use Middag\WordPress\Runtime\WpBootstrap;
use Psr\Log\LoggerInterface;

/**
 * The logger of what runs before the container, or when there is none: a boot
 * that failed, the activation, the uninstall. The filter of the application is
 * in the container, so the line hides what this library hides by itself.
 *
 * @internal
 */
final class LoggerWithoutContainer
{
    public static function create(): LoggerInterface
    {
        return new FailSafeLogger(new RedactingLogger(
            new ErrorLogFallbackLogger(),
            new WpSecretRedactor(new DefaultSecretRedactor(WpBootstrap::REDACTED_FRAGMENTS)),
        ));
    }
}
