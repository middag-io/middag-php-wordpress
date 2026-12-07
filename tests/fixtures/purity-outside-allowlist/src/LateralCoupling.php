<?php

declare(strict_types=1);

/**
 * middag-io/wordpress — MIDDAG WordPress adapter.
 *
 * @author      MIDDAG <opensource@middag.io>
 * @copyright   2026 MIDDAG (https://middag.io)
 * @license     Apache-2.0
 */

namespace Example\PurityFixture;

use Middag\Moodle\Runtime\Kernel;
use Monolog\Logger;
use Psr\Log\LoggerInterface;

/**
 * CI fixture: imports a class of the Moodle adapter, which no allowed package
 * declares, and a class of Monolog, an allowed runtime package that this
 * fixture does not require directly. The PSR import is allowed; the other two
 * are not.
 *
 * @internal
 */
final readonly class LateralCoupling
{
    public function __construct(
        public Kernel $kernel,
        public LoggerInterface $logger,
        public Logger $monolog,
    ) {}
}
