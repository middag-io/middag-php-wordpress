<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Exception;

use RuntimeException;
use Throwable;

/**
 * A product kernel that is not booted: before its first boot, or after a boot
 * that failed. Carries the product kernel class and, after a failure, the cause.
 *
 * @api
 */
final class KernelBootException extends RuntimeException
{
    /**
     * @param class-string $kernelClass
     */
    private function __construct(
        public readonly string $kernelClass,
        string $message,
        ?Throwable $previous = null,
    ) {
        parent::__construct($message, 0, $previous);
    }

    /**
     * @param class-string $kernelClass
     */
    public static function notBooted(string $kernelClass): self
    {
        return new self($kernelClass, sprintf('The kernel %s has not booted: call %s::init() first.', $kernelClass, $kernelClass));
    }

    /**
     * @param class-string $kernelClass
     */
    public static function failed(string $kernelClass, Throwable $cause): self
    {
        return new self($kernelClass, sprintf('The kernel %s failed to boot (%s: %s).', $kernelClass, $cause::class, $cause->getMessage()), $cause);
    }
}
