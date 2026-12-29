<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\Framework\Tests\Cases\Console\App\src;

use Middag\Framework\Bus\Attribute\RecurringCommand;

#[RecurringCommand(cron: '0 3 * * *')]
final class SendOrders {}
