<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Admin;

use Middag\Framework\Http\Contract\ExceptionRendererInterface;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * The renderer a test gives the admin entry alone: it records each status
 * the entry renders and delegates to the product's renderer, which the
 * kernel keeps. A refusal recorded here is the entry's own decision; one the
 * kernel's listener makes is rendered without it.
 *
 * @internal
 */
final class RecordingRenderer implements ExceptionRendererInterface
{
    /** @var list<int> */
    public static array $statuses = [];

    public function __construct(
        private readonly ExceptionRendererInterface $inner,
    ) {}

    public function render(Throwable $throwable, Request $request, int $statusCode, string $errorCode, string $message, bool $isJson): Response
    {
        self::$statuses[] = $statusCode;

        return $this->inner->render($throwable, $request, $statusCode, $errorCode, $message, $isJson);
    }
}
