<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Middag\WordPress\Tests\Cases\Database\App;

use Middag\Framework\Database\Contract\ConnectionAdapterInterface;
use Middag\Framework\Database\Contract\TransactionManagerInterface;
use Middag\Framework\Database\Contract\VersionTrackerInterface;
use Middag\WordPress\Database\WpTableNames;
use Symfony\Component\Mailer\MailerInterface;

/** What a service of a plugin receives. */
final readonly class Services
{
    public function __construct(
        public ConnectionAdapterInterface $connection,
        public TransactionManagerInterface $transactions,
        public VersionTrackerInterface $version,
        public WpTableNames $tables,
        public MailerInterface $mailer,
    ) {}
}
